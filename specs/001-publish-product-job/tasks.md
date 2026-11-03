# Tareas: PublishProductJob (reintentos, backoff e idempotencia)

Formato: `- [ ] T### [P?] [H#?] descripción — ruta/del/archivo`
- `[P]`: paralelizable (archivos distintos y sin dependencias pendientes dentro de la fase).
- `[H#]`: historia de spec.md a la que pertenece.
- Orden: Base → historias por prioridad → Cierre. Dentro de una historia: tests → modelo → servicio → endpoint.

## Fase 1 — Base (bloquea al resto)
- [x] T001 Migraciones, modelos y factories de `Product` y `MarketplacePublication` con `UNIQUE(product_id, marketplace)` — `database/migrations/`, `app/Models/`, `database/factories/`

## Fase 2 — H1 + H2 (P1)
Checkpoint: un job con la API sana deja 1 fila `published`; correrlo dos veces no crea otra.
- [x] T002 [P] [H1] `FakeMarketplaceClient` + `MarketplaceUnavailableException` + config `services.marketplace` — `app/Marketplace/`, `config/services.php`
- [x] T003 [H1][H2] `PublishProductJob`: `handle()` en el orden del plan (producto → ya publicado → API con clave → `createOrFirst`) y `WithoutOverlapping` — `app/Jobs/PublishProductJob.php` (depende de T001 y T002)

## Fase 3 — H3 + H4 (P2/P3)
Checkpoint: con la API caída, 4 intentos y luego `failed`.
- [x] T004 [H3][H4] Agregar `$tries`, `$timeout`, `backoff()`, reintento solo de `MarketplaceUnavailableException` y `failed()` al job — `app/Jobs/PublishProductJob.php`
- [x] T005 [P] [H1] Comando `app:lab-publish-products` — `app/Console/Commands/LabPublishProducts.php`
- [x] T006 [P] [H2][H3][H4] Tests Pest del job — `tests/Feature/PublishProductJobTest.php`

## Fase 4 — Cierre
- [x] T007 Pint + tests — `docker compose exec app vendor/bin/pint --format agent` y `docker compose exec app php artisan test`
- [ ] T008 (Wilber, a mano, sin IA) Modificar el backoff (p. ej. `[1, 5, 25]`) y verificarlo en `:delayed` de Redis — requisito "Lo podés modificar" del modo tutor
