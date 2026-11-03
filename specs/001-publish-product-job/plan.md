# Plan: PublishProductJob (reintentos, backoff e idempotencia)

Spec: `./spec.md`

## Resumen
Un job por producto (`PublishProductJob`) que publica en un marketplace simulado con `$tries`,
`backoff()` en segundos, `failed()` e idempotencia por restricción única `(product_id, marketplace)`
más una clave de idempotencia hacia la API falsa. Recibe el id del producto y la tienda, no el body.

## Contexto técnico
- **Stack**: Laravel 13, PHP 8.4 (contenedor `app`)
- **Persistencia**: Postgres 17 (publicaciones, `failed_jobs`), Redis 7 (cola y cache)
- **Tests**: Pest 5 (el prompt 02 dice PHPUnit; el proyecto trae Pest), feature tests
- **Restricciones**: AGENTS.md (generadores `make:*`, Pint al final, modelos con factory), `declare(strict_types=1)`, convención `app:lab-*` para ejemplos

## Archivos
| Archivo | Nuevo/Modifica | Qué |
|---|---|---|
| `database/migrations/*_create_products_table.php` | N | `id`, `name`, `price` (decimal), timestamps |
| `database/migrations/*_create_marketplace_publications_table.php` | N | `product_id` FK, `marketplace`, `status` (`published`/`failed`), `external_id` nullable, `published_at` nullable; `UNIQUE(product_id, marketplace)` |
| `app/Models/Product.php` + `database/factories/ProductFactory.php` | N | modelo mínimo |
| `app/Models/MarketplacePublication.php` + factory | N | `$fillable`, relación `product` |
| `app/Marketplace/FakeMarketplaceClient.php` | N | `publish(Product, string $marketplace, string $idempotencyKey): string`; falla al azar según `config('services.marketplace.failure_rate')` con `MarketplaceUnavailableException`; idempotente por clave con `Cache::add` (atómico, sin TTL) |
| `app/Marketplace/MarketplaceUnavailableException.php` | N | fallo transitorio |
| `config/services.php` | M | `marketplace.failure_rate` ← `env('MARKETPLACE_FAILURE_RATE', 0.5)` |
| `app/Jobs/PublishProductJob.php` | N | ver diseño abajo |
| `app/Console/Commands/LabPublishProducts.php` | N | `app:lab-publish-products {--count=10}`: crea productos con factory y encola un job por cada uno |
| `tests/Feature/PublishProductJobTest.php` | N | dos ejecuciones → 1 fila; API caída → `failed()` marca `failed`; reintento con `release`; producto inexistente se descarta |

### Diseño de `PublishProductJob`
- Constructor: `int $productId`, `string $marketplace`.
- `$tries = 4`, `$timeout = 30` (menor que `retry_after` = 90), `backoff()` → `[2, 10, 50]` (segundos; 3 esperas para 4 intentos).
- `middleware()`: `WithoutOverlapping("{productId}:{marketplace}")`.
- `handle(FakeMarketplaceClient $client)`, en orden:
  1. Producto inexistente → `$this->delete()` antes de tocar la tabla; tienda desconocida → `$this->fail(...)`.
  2. Publicación ya `published` → retorna.
  3. Llama a la API con clave `"{productId}:{marketplace}"`; solo `MarketplaceUnavailableException` se relanza para reintentar, otra excepción → `$this->fail($e)`.
  4. Guarda con `createOrFirst` (`status=published`, `external_id`, `published_at`); si había fila `failed`, la actualiza a `published`.
- `failed(Throwable)`: `updateOrCreate` con `status=failed` y loguea. `failed` significa "resultado desconocido" (también por timeout o `MaxAttemptsExceeded`).

## Decisiones
- Pasar el id y no el body — body completo — payload más chico y datos siempre actuales al ejecutar.
- Índice único + `createOrFirst` — `if (exists) create` o `firstOrCreate` — el insert-primero es atómico; el `firstOrCreate` bajo carrera aborta la transacción en Postgres.
- Sin estado `publishing` — fila `publishing` antes de llamar a la API — el estado no es un lock y deja filas huérfanas tras un corte.
- `WithoutOverlapping` en el job — confiar solo en la base — el índice único protege la fila, no la llamada a la API.
- Reintentar solo `MarketplaceUnavailableException` — reintentar todo — los errores de programación o de datos no se arreglan reintentando.
- Clave de idempotencia hacia la API — confiar solo en la base local — cubre "la API aceptó pero el job murió".
- No usar `ShouldBeUnique` — evita encolar duplicados pero no la doble ejecución, que es el problema real.
- Backoff como array fijo — fórmula calculada — explícito y fácil de cambiar a mano.
- Cliente como clase concreta (sin interfaz) — interfaz + binding — alcanza para mockearla en tests.

## Riesgos
- `backoff()` va en segundos, no en milisegundos.
- Los workers cargan el código una vez: tras escribir el job, `docker compose restart horizon`.
- `retry_after` = 90 s vs. duración del job: el cliente falso debe ser rápido.
- `failed_jobs` sigue en Postgres (driver `database-uuids`), no en Redis.
- La idempotencia del cliente falso es volátil (cache de Redis; un `cache:clear` borra las claves); la real vive en el proveedor.
- Confirmar `QUEUE_CONNECTION=redis` en `.env` (el default de `config/queue.php` es `database`) y, en el paso 6, que el `timeout` del supervisor de Horizon sea mayor que `$timeout`.
- Tests: ejecutar `handle()` real con el cliente mockeado y verificar el reintento con `withFakeQueueInteractions()` (`assertReleased`); no limitarse a asertar constantes.
