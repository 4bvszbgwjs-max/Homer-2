<?php

declare(strict_types=1);

namespace App\Http;

use App\Admin\AdminIdentity;
use App\Admin\AdminAccounts;
use App\Admin\SecurityPolicy;
use App\Notifications\AdminSpreadsheet;
use App\Notifications\AdminTransfer;
use App\Notifications\Directory;
use App\Notifications\ExportCipher;
use App\Notifications\ExportJobs;
use App\Notifications\Resource;
use App\Notifications\ScenarioRouting;
use App\Notifications\SensitiveData;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class AdminController
{
    private const SEARCH = ['recipient' => ['name', 'phone', 'email'], 'channel' => ['code', 'name'], 'scenario' => ['title', 'description'],
        'message' => ['subject', 'eventId', 'recipientId'], 'sending' => ['subject', 'destination', 'uuid'], 'eventlog' => ['event', 'initiator']];
    private const SEARCH_SENSITIVE = [
        'recipient' => ['name', 'phone', 'email'],
        'message' => ['subject', 'recipientId'],
        'sending' => ['subject', 'destination'],
    ];

    public function login(Request $request, AdminAccounts $accounts): View|RedirectResponse
    {
        if ($accounts->identity($request) !== null) {
            return redirect()->route('admin.directory', ['resource' => 'channel']);
        }

        $requiresLogin = $accounts->requiresLogin();

        return view('admin', [
            'resource' => null,
            'requiresLogin' => $requiresLogin,
            'legacyDisabled' => ! $requiresLogin && ! SecurityPolicy::legacyAdminAllowed(
                (string) app()->environment(),
                (bool) config('homer.allow_legacy_admin'),
            ),
        ]);
    }

    public function authenticate(Request $request, AdminAccounts $accounts): RedirectResponse
    {
        $credentials = $request->validate(['login' => 'nullable|string|max:64', 'password' => 'required|string|max:1024']);
        if (! $accounts->authenticate($request, $credentials['login'] ?? null, $credentials['password'])) {
            return back()->withErrors(['password' => 'Неверные данные для входа.']);
        }

        return redirect()->route('admin.directory', ['resource' => 'channel']);
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }

    public function index(Request $request, string $resource): View
    {
        $type = Resource::from($resource);
        $query = $type->query()->orderByDesc($type->key());
        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $term = '%'.addcslashes(mb_substr($search, 0, 200), '\\%_').'%';
            $exact = trim(mb_substr($search, 0, 200));
            $query->where(function ($filter) use ($resource, $term, $exact): void {
                foreach (self::SEARCH[$resource] as $field) {
                    if (in_array($field, self::SEARCH_SENSITIVE[$resource] ?? [], true)) {
                        $filter->orWhere($field, SensitiveData::encryptDeterministic($exact));
                    } else {
                        $filter->orWhereLike($field, $term);
                    }
                }
            });
        }
        $status = $request->query('status');
        if (in_array($type, [Resource::Message, Resource::Sending], true)
            && is_string($status) && preg_match('/^[0-8]$/D', $status)) {
            $query->where('status', (int) $status);
        }
        $rows = ($type === Resource::EventLog
            ? $query->cursorPaginate(25)
            : $query->simplePaginate(25))
            ->withQueryString()->through(fn (object $row) => $this->present($type, $row));

        return view('admin', ['resource' => $type, 'rows' => $rows]);
    }

    public function form(Request $request, Directory $directory, string $resource, ?string $key = null): View
    {
        $type = Resource::from($resource);

        return view('admin', [
            'resource' => $type,
            'key' => $key,
            'record' => $key === null ? [] : $this->present($type, $directory->find($type, $key)),
            'scenarioChannels' => $type === Resource::Scenario ? $this->scenarioChannels() : [],
        ]);
    }

    public function preview(Request $request, Directory $directory, ScenarioRouting $routing, ?string $key = null): RedirectResponse
    {
        $type = Resource::Scenario;
        $record = $key === null ? [] : $this->present($type, $directory->find($type, $key));
        $response = redirect()->route($key === null ? 'admin.create' : 'admin.edit', ['resource' => 'scenario', 'key' => $key])
            ->withInput($this->scenarioInput($request));
        try {
            $data = $request->validate(['preview_phone' => 'required|string|max:200', 'preview_metadata' => 'nullable|string|max:8000']);
            $draft = $directory->scenarioDraft($this->formData($request, $type));
            $metadata = isset($data['preview_metadata']) ? JsonPayload::object($data['preview_metadata']) : [];
            $recipientRow = Resource::Recipient->query()
                ->where('phone', SensitiveData::encryptDeterministic($data['preview_phone']))
                ->where('isDeleted', false)->first();
            if ($recipientRow === null) {
                throw ValidationException::withMessages(['preview_phone' => 'Активный получатель с таким телефоном не найден.']);
            }
            $recipient = SensitiveData::decryptRecipient(clone $recipientRow);
        } catch (JsonException | ValidationException $error) {
            return $response->withErrors($error instanceof ValidationException ? $error->errors() : ['rules' => 'Проверьте данные сценария.']);
        }

        $record = array_replace($record, $draft);
        $channels = $this->scenarioChannels();
        $available = $channels->where('isDeleted', false)->pluck('sender', 'code');
        $selection = [];
        if (! ($record['isDeleted'] ?? false)) {
            $first = json_decode(json_encode($record['channelsFirstOf'] ?? [], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $every = json_decode(json_encode($record['channelsEveryOf'] ?? [], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $rules = $routing->selectChannels($first, $every, $recipient, $available, $metadata);
            foreach ($rules as $code => $rule) {
                $selection[] = [
                    'code' => $code,
                    'hasDestination' => $routing->destination($metadata, $recipient, $rule, $available->get($code)) !== null,
                ];
            }
        }

        return $response->with('scenario_preview', $selection);
    }

    private function scenarioChannels(): Collection
    {
        return Resource::Channel->query()->orderBy('name')->get(['code', 'name', 'sender', 'isDeleted']);
    }

    public function save(Request $request, AdminTransfer $transfer, string $resource, ?string $key = null): RedirectResponse
    {
        $type = Resource::from($resource);
        $this->validateKey($type, $key);
        try {
            $input = $this->formData($request, $type);
            DB::transaction(function () use ($request, $transfer, $type, $input, $key): void {
                $record = $transfer->save($type, $input, $key);
                $actor = $request->attributes->get('admin');
                AdminAccounts::audit($actor->login, $key === null ? 'create' : 'update',
                    $type->value, (string) $record[$type->key()], actorId: $actor->id ?? null);
            }, 3);
        } catch (JsonException) {
            return $this->invalidForm($request, $type, ['payload' => 'Проверьте формат JSON в настройках записи.']);
        } catch (ValidationException $exception) {
            return $this->invalidForm($request, $type, $exception->errors());
        }

        return redirect()->route('admin.directory', ['resource' => $resource])->with('status', 'Запись сохранена.');
    }

    public function export(Request $request, AdminSpreadsheet $sheets, string $resource): SymfonyResponse
    {
        $type = Resource::from($resource);
        $format = $request->query('format', 'json');
        abort_unless(in_array($format, ['json', 'csv', 'xlsx'], true), 400);
        try {
            $sheets->assertExportable($type);
        } catch (ValidationException $exception) {
            return redirect()->route('admin.directory', ['resource' => $resource])->withErrors($exception->errors());
        }
        $actor = $request->attributes->get('admin');
        AdminAccounts::audit($actor->login ?? 'admin', 'export', $type->value, $format, actorId: $actor->id ?? null);
        $filename = "signal-$resource.$format";
        $headers = ['Cache-Control' => 'no-store'];

        if ($format === 'csv') {
            return response()->streamDownload(fn () => $sheets->writeCsv($type), $filename, $headers + ['Content-Type' => 'text/csv; charset=utf-8']);
        }
        if ($format === 'xlsx') {
            try {
                $path = $sheets->writeXlsx($type);
            } catch (ValidationException $exception) {
                return redirect()->route('admin.directory', ['resource' => $resource])->withErrors($exception->errors());
            }

            return response()->download($path, $filename, $headers + ['Content-Type' => AdminSpreadsheet::XLSX_TYPE])->deleteFileAfterSend();
        }

        return response()->streamDownload(function () use ($type): void {
            echo "[\n";
            $separator = '';
            foreach ($type->query()->lazyById(250, $type->key()) as $row) {
                echo $separator.json_encode($type->serialize($row), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $separator = ",\n";
            }
            echo "\n]\n";
        }, $filename, $headers + ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public function exportAsync(Request $request, ExportJobs $exports, string $resource): RedirectResponse
    {
        $type = Resource::from($resource);
        $format = (string) $request->input('format', 'xlsx');
        abort_unless(in_array($format, ['json', 'csv', 'xlsx'], true), 400);
        $actor = $request->attributes->get('admin');
        try {
            $id = $exports->enqueue($type, $format, (string) ($actor->login ?? 'admin'), $actor->id ?? null);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }
        AdminAccounts::audit(
            (string) ($actor->login ?? 'admin'),
            'export_async',
            $type->value,
            $format,
            actorId: $actor->id ?? null,
        );

        return redirect()->route('admin.directory', ['resource' => $resource])
            ->with('status', "Экспорт #{$id} поставлен в очередь.")
            ->with('export_download', route('admin.export.download', ['id' => $id]));
    }

    public function downloadExport(Request $request, ExportJobs $exports, int $id): SymfonyResponse
    {
        $actor = $request->attributes->get('admin');
        abort_if(! $actor instanceof AdminIdentity, 403);
        $job = $exports->readyFor($id, $actor);
        abort_if($job === null, 404);
        $path = (string) ($job['path'] ?? '');
        $dir = (string) config('homer.export_dir', storage_path('app/exports'));
        $real = realpath($path);
        $root = realpath($dir);
        if ($real === false || $root === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            abort(404);
        }
        $name = basename($real);
        $displayName = ExportCipher::isSealed($name) ? substr($name, 0, -4) : $name;
        $downloadPath = $real;
        $deleteAfterSend = false;
        if (ExportCipher::isSealed($name)) {
            try {
                $plaintext = ExportCipher::open($real);
                $downloadPath = tempnam(sys_get_temp_dir(), 'signal-export-');
                if ($downloadPath === false || file_put_contents($downloadPath, $plaintext) === false) {
                    throw new \RuntimeException('export_download_unavailable');
                }
                chmod($downloadPath, 0600);
                $deleteAfterSend = true;
            } catch (\Throwable $error) {
                logger()->error('Export decryption failed.', ['export_id' => $id, 'error_class' => $error::class]);
                abort(500);
            }
        }
        $mime = match (pathinfo($displayName, PATHINFO_EXTENSION)) {
            'csv' => 'text/csv; charset=utf-8',
            'xlsx' => AdminSpreadsheet::XLSX_TYPE,
            default => 'application/json',
        };
        AdminAccounts::audit(
            (string) ($actor->login ?? 'admin'),
            'export_download',
            'export',
            (string) $id,
            actorId: $actor->id ?? null,
        );

        $response = response()->download($downloadPath, $displayName, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store',
        ]);

        return $deleteAfterSend ? $response->deleteFileAfterSend() : $response;
    }

    public function exportJobs(Request $request, ExportJobs $exports): View
    {
        $actor = $request->attributes->get('admin');
        abort_if(! $actor instanceof AdminIdentity, 403);

        return view('admin', [
            'resource' => null,
            'panel' => 'exports',
            'panelTitle' => 'Экспорты',
            'exports' => $exports->listFor($actor),
        ]);
    }

    public function import(Request $request, AdminTransfer $transfer, AdminSpreadsheet $sheets, string $resource): RedirectResponse
    {
        $request->validate(['records' => 'required|file|max:2048']);
        try {
            $file = $request->file('records');
            if (! $file instanceof \Illuminate\Http\UploadedFile) {
                throw ValidationException::withMessages(['records' => 'Загрузите файл JSON, CSV или XLSX.']);
            }
            $type = Resource::from($resource);
            $contents = $file->get();
            if (! is_string($contents)) {
                throw ValidationException::withMessages(['records' => 'Не удалось прочитать загруженный файл.']);
            }
            $rows = match (strtolower($file->getClientOriginalExtension())) {
                'json' => JsonPayload::objects($contents),
                'csv', 'xlsx' => $sheets->read($type, $file->getPathname(), strtolower($file->getClientOriginalExtension())),
                default => throw ValidationException::withMessages(['records' => 'Загрузите файл JSON, CSV или XLSX.']),
            };
            if (count($rows) > 1000) {
                throw ValidationException::withMessages(['records' => 'В одном файле может быть до 1000 записей.']);
            }
            $count = DB::transaction(function () use ($request, $transfer, $type, $rows): int {
                $imported = $transfer->import($type, $rows);
                $actor = $request->attributes->get('admin');
                AdminAccounts::audit($actor->login, 'import', $type->value, count: $imported, actorId: $actor->id ?? null);

                return $imported;
            }, 3);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('status', 'Импортировано записей: '.$count);
    }

    public function delete(Request $request, AdminTransfer $transfer, string $resource, string $key): RedirectResponse
    {
        $type = Resource::from($resource);
        $this->validateKey($type, $key);
        DB::transaction(function () use ($request, $transfer, $type, $key): void {
            $transfer->remove($type, $key);
            $actor = $request->attributes->get('admin');
            AdminAccounts::audit($actor->login, 'delete', $type->value, $key, actorId: $actor->id ?? null);
        }, 3);

        $status = $type === Resource::Channel ? 'Канал отключён.' : 'Запись удалена.';

        return redirect()->route('admin.directory', ['resource' => $resource])->with('status', $status);
    }

    private function validateKey(Resource $resource, ?string $key): void
    {
        abort_if($key !== null && $resource->key() === 'id' && filter_var($key, FILTER_VALIDATE_INT) === false, 404);
    }

    private function invalidForm(Request $request, Resource $resource, array $errors): RedirectResponse
    {
        $response = back()->withErrors($errors);

        return $resource === Resource::Scenario ? $response->withInput($this->scenarioInput($request)) : $response;
    }

    private function scenarioInput(Request $request): array
    {
        $fields = $request->input('fields');
        $input = ['fields' => is_array($fields) ? array_filter($fields, 'is_string') : []];
        foreach (['preview_phone', 'preview_metadata'] as $field) {
            if (is_string($request->input($field))) {
                $input[$field] = $request->input($field);
            }
        }

        return $input;
    }

    private function present(Resource $resource, object $row): array
    {
        $data = $resource->serialize($row);
        if ($resource === Resource::Sending) {
            $data += ['attempts' => $row->attempts, 'deliveryError' => $row->deliveryError, 'retryAt' => $row->retryAt];
        }

        return $data;
    }

    private function formData(Request $request, Resource $resource): array
    {
        if (is_string($request->input('payload'))) {
            abort_if(strlen($request->input('payload')) > 65536, 413);

            return $resource === Resource::Message
                ? get_object_vars(JsonPayload::singleObject($request->input('payload')))
                : JsonPayload::object($request->input('payload'));
        }

        $fields = $request->validate(['fields' => 'required|array'])['fields'];
        $schema = config("homer_admin.resources.{$resource->value}.fields") + ['isDeleted' => ['Пометка удаления', 'bool']];
        $result = [];
        foreach ($schema as $name => [, $type]) {
            $value = $fields[$name] ?? null;
            if ($resource === Resource::Recipient && in_array($name, ['email', 'telegramChatId'], true) && array_key_exists($name, $fields)
                && ($value === null || $value === '')) {
                $result[$name] = null;

                continue;
            }
            if (! is_string($value) || $value === '' || $type === 'readonly') {
                continue;
            }
            $result[$name] = match ($type) {
                'bool' => $value === '1',
                'json' => json_decode($value, $resource !== Resource::Message, flags: JSON_THROW_ON_ERROR),
                default => $value,
            };
        }

        JsonPayload::objects(json_encode((object) $result, JSON_THROW_ON_ERROR));

        return $result;
    }
}
