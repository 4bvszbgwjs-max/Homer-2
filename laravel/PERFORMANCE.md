# Throughput tuning

The delivery path uses the existing PostgreSQL `FOR UPDATE SKIP LOCKED` claim
queue. The safe throughput knobs are:

- `HOMER_PREPARE_BATCH` — messages prepared per scheduler tick, default 1000.
- `HOMER_PREPARE_SENDINGS_LIMIT` — sendings created by one prepare batch,
  default 5000.
- `HOMER_DELIVER_BATCH` — sendings claimed by one delivery worker iteration,
  default 100.
- `HOMER_CONSUMER_PREFETCH` — RabbitMQ prefetch, default 50.

For sustained high volume, run dedicated workers instead of relying only on the
one-second scheduler tick:

```sh
php artisan homer:prepare-worker --limit=1000
php artisan homer:deliver-worker
```

In Compose, the delivery worker is available in the `scale` profile:

```sh
docker compose --profile scale up -d --scale delivery=4
```

Each worker claims different rows with `SKIP LOCKED`; no external lock is
required. Delivery results from one claimed batch are now settled together:
one parent lock, one aggregate refresh, and one event-log insert per batch.

The worker also reuses one outgoing AMQP connection and one SMTP transport per
channel while a batch is running; both are closed when the batch is settled.
This removes a TCP/TLS handshake from every notification without weakening the
existing endpoint/DNS validation.

HTTP provider calls remain sequential inside a worker. Scale delivery workers
to add provider concurrency, and keep per-provider limits/circuit breakers in
place.
