<?php

use App\Notifications\SensitiveData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->resizeColumns();
        $this->convertJsonColumnsToText();
        $this->encryptRecipients();
        $this->encryptMessages();
        $this->encryptSendings();
    }

    public function down(): void
    {
        $this->decryptRecipients();
        $this->decryptMessages();
        $this->decryptSendings();
        $this->restoreJsonColumns();
        $this->shrinkColumns();
    }

    private function resizeColumns(): void
    {
        Schema::table('recipients', function (Blueprint $table): void {
            $table->string('phone', 2000)->change();
            $table->string('name', 2000)->nullable()->default('')->change();
            $table->string('email', 2000)->nullable()->default('')->change();
            $table->string('applicationFirebaseToken', 2000)->nullable()->change();
            $table->string('telegramChatId', 2000)->nullable()->change();
        });
        Schema::table('messages', function (Blueprint $table): void {
            $table->string('subject', 2000)->default('')->change();
            $table->string('shortContent', 2000)->nullable()->default('')->change();
            $table->string('recipientId', 2000)->change();
        });
        Schema::table('sendings', function (Blueprint $table): void {
            $table->string('subject', 2000)->default('')->change();
            $table->string('destination', 2000)->default('')->change();
        });
    }

    private function shrinkColumns(): void
    {
        Schema::table('recipients', function (Blueprint $table): void {
            $table->string('phone', 200)->change();
            $table->string('name', 200)->nullable()->default('')->change();
            $table->string('email', 200)->nullable()->default('')->change();
            $table->string('applicationFirebaseToken', 200)->nullable()->change();
            $table->string('telegramChatId', 100)->nullable()->change();
        });
        Schema::table('messages', function (Blueprint $table): void {
            $table->string('subject', 200)->default('')->change();
            $table->string('shortContent', 200)->nullable()->default('')->change();
            $table->string('recipientId', 200)->change();
        });
        Schema::table('sendings', function (Blueprint $table): void {
            $table->string('subject', 200)->default('')->change();
            $table->string('destination', 200)->default('')->change();
        });
    }

    private function convertJsonColumnsToText(): void
    {
        DB::statement('ALTER TABLE messages ALTER COLUMN metadata DROP DEFAULT');
        DB::statement('ALTER TABLE messages ALTER COLUMN tags DROP DEFAULT');
        DB::statement('ALTER TABLE messages ALTER COLUMN metadata TYPE text USING metadata::text');
        DB::statement('ALTER TABLE messages ALTER COLUMN tags TYPE text USING tags::text');
        DB::statement("ALTER TABLE messages ALTER COLUMN metadata SET DEFAULT '{}'");
        DB::statement("ALTER TABLE messages ALTER COLUMN tags SET DEFAULT '[]'");
    }

    private function restoreJsonColumns(): void
    {
        DB::statement('ALTER TABLE messages ALTER COLUMN metadata DROP DEFAULT');
        DB::statement('ALTER TABLE messages ALTER COLUMN tags DROP DEFAULT');
        DB::statement('ALTER TABLE messages ALTER COLUMN metadata TYPE jsonb USING metadata::jsonb');
        DB::statement('ALTER TABLE messages ALTER COLUMN tags TYPE jsonb USING tags::jsonb');
        DB::statement("ALTER TABLE messages ALTER COLUMN metadata SET DEFAULT '{}'::jsonb");
        DB::statement("ALTER TABLE messages ALTER COLUMN tags SET DEFAULT '[]'::jsonb");
    }

    private function encryptRecipients(): void
    {
        DB::table('recipients')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('recipients')->where('id', $row->id)->update(
                    SensitiveData::encryptRecipientFields([
                        'phone' => $row->phone,
                        'name' => $row->name,
                        'email' => $row->email,
                        'applicationFirebaseToken' => $row->applicationFirebaseToken,
                        'telegramChatId' => $row->telegramChatId,
                    ]),
                );
            }
        });
    }

    private function encryptMessages(): void
    {
        DB::table('messages')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('messages')->where('id', $row->id)->update(
                    SensitiveData::encryptMessageFields([
                        'subject' => $row->subject,
                        'recipientId' => $row->recipientId,
                        'content' => $row->content,
                        'shortContent' => $row->shortContent,
                        'htmlContent' => $row->htmlContent,
                        'metadata' => $row->metadata,
                        'tags' => $row->tags,
                    ]),
                );
            }
        });
    }

    private function encryptSendings(): void
    {
        DB::table('sendings')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('sendings')->where('id', $row->id)->update(
                    SensitiveData::encryptSendingFields([
                        'subject' => $row->subject,
                        'content' => $row->content,
                        'destination' => $row->destination,
                    ]),
                );
            }
        });
    }

    private function decryptRecipients(): void
    {
        DB::table('recipients')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('recipients')->where('id', $row->id)->update([
                    'phone' => SensitiveData::decrypt($row->phone),
                    'name' => SensitiveData::decrypt($row->name),
                    'email' => SensitiveData::decrypt($row->email),
                    'applicationFirebaseToken' => SensitiveData::decrypt($row->applicationFirebaseToken),
                    'telegramChatId' => SensitiveData::decrypt($row->telegramChatId),
                ]);
            }
        });
    }

    private function decryptMessages(): void
    {
        DB::table('messages')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('messages')->where('id', $row->id)->update([
                    'subject' => SensitiveData::decrypt($row->subject),
                    'recipientId' => SensitiveData::decrypt($row->recipientId),
                    'content' => SensitiveData::decrypt($row->content),
                    'shortContent' => SensitiveData::decrypt($row->shortContent),
                    'htmlContent' => SensitiveData::decrypt($row->htmlContent),
                    'metadata' => SensitiveData::decrypt($row->metadata),
                    'tags' => SensitiveData::decrypt($row->tags),
                ]);
            }
        });
    }

    private function decryptSendings(): void
    {
        DB::table('sendings')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('sendings')->where('id', $row->id)->update([
                    'subject' => SensitiveData::decrypt($row->subject),
                    'content' => SensitiveData::decrypt($row->content),
                    'destination' => SensitiveData::decrypt($row->destination),
                ]);
            }
        });
    }
};
