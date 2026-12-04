# Нагрузочный профиль и масштабирование

## Целевой профиль

1 000 000 сообщений в день — это в среднем **11,6 сообщения/с**. Проектный запас должен быть не менее 5–10×, то есть система должна держать **60–120 сообщений/с** без роста задержки. Это профиль «много транзакционных сообщений», а не поток 1 млн/с: PostgreSQL + RabbitMQ здесь уместны, Kafka нужна только при переходе к десяткам тысяч событий в секунду.

## Что ограничивало прежнюю конфигурацию

- `homer:deliver` запускался планировщиком раз в секунду с батчем 10 — теоретический потолок около 864 тыс./день без учёта задержек провайдеров.
- API-rate-limit по умолчанию 600/мин на токен+IP — ниже среднего темпа 1 млн/день.
- RabbitMQ prefetch был жёстко равен 10.
- В hot-path доставки были отдельные запросы канала и сообщения на каждую отправку.

## Что изменено

- **Отдельный worker:** `homer:deliver-worker` крутит батчи непрерывно; в Compose добавлен сервис `delivery` (профиль `scale`). Запуск нескольких реплик:

  ```sh
  docker compose --profile scale up -d --scale delivery=4
  ```

  Каждый worker использует существующий `FOR UPDATE SKIP LOCKED`-claim, поэтому отправки не дублируются.
- **Батч доставки** по умолчанию 100 (`HOMER_DELIVER_BATCH`), API-лимиты — 10 000/мин на токен+IP (`HOMER_API_RATE_LIMIT`, `HOMER_CALLBACK_RATE_LIMIT`).
- **Prefetch RabbitMQ** настраивается через `HOMER_CONSUMER_PREFETCH` (по умолчанию 50); несколько consumer-реплик можно запускать через `--scale consumer=N`.
- **Кэш в батче доставки:** канал, расшифрованный config и сообщение переиспользуются в пределах одного batch worker-а, а не читаются заново для каждой отправки.
- **Индексы:** `sendings (uuid, channel)` для callback-запросов и частичный индекс по `sendings ("updatedAt")` для ошибок/метрик.
- **Retention:** для 1 млн/день рекомендуется включить `HOMER_PURGE_EXPIRED=true`; старые `messages` и `sendings` удаляются пакетами, а не накапливаются бесконечно.

## Что ещё нужно на инфраструктуре

1. Поставить **PgBouncer** перед PostgreSQL в transaction pooling; PHP workers не должны создавать по соединению на каждый HTTP-запрос.
2. Для PostgreSQL задать адекватные `shared_buffers`, `work_mem`, autovacuum и мониторинг bloat; при сотнях миллионов строк рассмотреть партиционирование `sendings` по месяцу.
3. RabbitMQ: quorum queues уже используются; для роста добавить consumer-реплики и следить за `x-overflow=reject-publish`, depth и unacked.
4. Провайдеры: включать circuit breaker, per-channel rate limits и отдельные worker-пулы, чтобы медленный SMTP не блокировал push/SMS.
5. Наблюдаемость: `/metrics` уже отдаёт snapshot; добавить алерты на `oldest ready`, provider failures, RabbitMQ depth, PostgreSQL connections и p95 latency.

## Сравнение с открытыми проектами

| Проект | Подход | Что полезно нам |
|---|---|---|
| Novu | Workflow/digest-движок, multi-channel, отдельные trigger/execution/delivery-слои | Разделение подготовки, маршрутизации и доставки; digest для снижения нагрузки |
| Listmonk | Go + PostgreSQL, multi-threaded SMTP-очереди, rate limiting | Пакетная обработка каналов, явные лимиты провайдеров, SQL-сегментация |
| notifyhub-service | Spring Boot + RabbitMQ, delayed exchange, multi-threaded consumer | Отдельные retry/очереди и горизонтальное масштабирование consumer-ов |
| Homer / Авторусь Сигнал | Laravel Octane + PostgreSQL claim + RabbitMQ + worker-реплики | Меньше компонентов; при 1 млн/день достаточно при правильной настройке PostgreSQL и worker-пула |

Источники, использованные для сравнения:

- https://github.com/novuhq/novu
- https://docs.novu.co/platform/how-novu-works
- https://github.com/knadh/listmonk
- https://github.com/kxng0109/notifyhub-service
- https://github.com/HariBejju/High-throughput-notification-engine
- https://dev.to/avaneeshyadav/system-design-building-a-notification-service-for-50-million-users-3735
