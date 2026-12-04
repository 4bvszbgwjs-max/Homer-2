# Проверка проекта

## Что проверяется

1. **Синтаксис и целостность:** `php -l` по всем PHP-файлам, валидность `composer.json`.
2. **Чистая логика:** jitter ретраев, метки статусов, контракты исправлений (`tests/unit-regression.php`).
3. **Сборка и шаблоны:** Docker-образ, компиляция Blade (`artisan view:cache`).
4. **Поведение с БД:** smoke на PostgreSQL 16 и 17, `delivery-regression`, admin-регрессии, SMTP STARTTLS.
5. **Статический анализ:** PHPStan уровень 8 (блокирующий).

## Локально

POSIX / Git Bash:

```sh
cd laravel
sh scripts/verify.sh
```

Windows (PowerShell):

```powershell
cd laravel
php tests/unit-regression.php
composer validate --no-check-publish --no-interaction
```

Полные регрессии требуют Docker:

```sh
cd laravel
bash tests/smoke-compose.sh homer-octane:local
```

Бэкапы включаются отдельным профилем (в обычном `up` не стартуют):

```sh
docker compose --profile backup up -d backup
```

## CI

Workflow `.github/workflows/laravel.yml` на каждый push в `main` и PR:

- `php -l` по всему проекту;
- `composer validate`;
- `artisan view:cache` (ловит ошибки Blade);
- `tests/unit-regression.php`;
- PHPStan (уровень 5, блокирующий);
- `composer audit --locked`;
- smoke-compose на PostgreSQL 16/17;
- backup/restore на PostgreSQL 16/17 и healthcheck последнего backup;
- SMTP STARTTLS-регрессия.

## Критерии приёмки

- Все шаги CI зелёные, включая PHPStan.
- `tests/unit-regression.php` — 0 провалов.
- `git status` чистый, коммит запушен в `main`.
- Миграции применяются на чистой БД (`migrate --force`).

## Ручной smoke после деплоя

1. `GET /ping` → 200.
2. `GET /ready` → 200 (БД и брокер доступны).
3. `GET /metrics` с `Authorization: Bearer $HOMER_METRICS_TOKEN` → 200.
4. API: создать получателя и сообщение, убедиться, что появились `sendings` и статус меняется.
5. Админка: вход, список, экспорт CSV/XLSX, удаление с подтверждением.

## Если проверка упала

Пришлите шаг CI и хвост лога: по `GALAXY`/`buildLog` или `serverMessage` причина обычно однозначна. Локальные падения unit-набора воспроизводятся командой выше без БД и vendor.
