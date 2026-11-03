# Spec: PublishProductJob (reintentos, backoff e idempotencia)

Fecha: 2026-10-29 · Estado: aprobado
Capacidad: marketplace-publishing → `specs/_sistema/marketplace-publishing.md`
Pedido original: "Planifica la implementacion de la tarea encomendada" (paso 5 del prompt 02: Redis + Horizon)

## Por qué
Publicar productos en un marketplace llama a una API externa que a veces falla. Hay que reintentar
sin perder el trabajo y sin publicar dos veces el mismo producto, aunque el job se ejecute más de
una vez (la cola entrega "al menos una vez").

## Historias de usuario

### H1 — Publicar un producto (P1)
Como operador, quiero encolar la publicación de un producto en una tienda, para no bloquear la app.
- **Prueba independiente**: encolar uno con la API sana → queda una publicación `published` con su identificador externo.

### H2 — No duplicar (P1)
Como operador, quiero que publicar dos veces el mismo producto en la misma tienda no cree una segunda publicación.
- **Prueba independiente**: ejecutar el mismo job dos veces → una sola fila y una sola llamada efectiva a la API.

### H3 — Reintentar con espera creciente (P2)
Como operador, quiero que un fallo transitorio se reintente con esperas crecientes, para absorber caídas cortas.
- **Prueba independiente**: con la API fallando, el job reintenta hasta 4 veces, con esperas crecientes (en segundos).

### H4 — Registrar el fallo definitivo (P3)
Como operador, quiero que al agotar los intentos la publicación quede marcada `failed`, para poder verla y reintentarla.
- **Prueba independiente**: API siempre caída → tras el último intento, estado `failed` y una fila en `failed_jobs`.

## Cambios a la spec del sistema

### AGREGADOS

#### Requisito: Publicar producto en tienda
El sistema DEBE publicar de forma asíncrona un producto en una tienda y registrar su identificador externo.
- **Escenario**: Dado un producto sin publicar, cuando se encola su publicación y la API responde, entonces queda `published` con identificador externo.

#### Requisito: Publicación única por producto y tienda
El sistema DEBE garantizar, a nivel de datos, a lo sumo una publicación por (producto, tienda), aun con ejecuciones concurrentes o repetidas.
- **Escenario**: Dado un producto ya publicado, cuando el job corre de nuevo, entonces no se crea otra ni se vuelve a llamar a la API.

#### Requisito: Tolerar la ejecución repetida tras un corte
El sistema DEBE evitar una segunda publicación en el marketplace si la API aceptó la primera pero el proceso murió antes de registrarla.
- **Escenario**: Dado que la API aceptó y el proceso cayó, cuando el job reintenta, entonces la tienda recibe la misma publicación (misma clave de idempotencia) y se registra una sola.

#### Requisito: Reintento con espera creciente
El sistema DEBE reintentar hasta 4 intentos totales ante fallos de la API, con esperas crecientes entre intentos.
- **Escenario**: Dada una API que falla, cuando el job se ejecuta, entonces se reintenta con esperas crecientes hasta el cuarto intento.

#### Requisito: Fallo definitivo visible
El sistema DEBE marcar la publicación como `failed` al agotar los intentos.
- **Escenario**: Dada una API siempre caída, cuando se agota el último intento, entonces la publicación queda `failed`.

## Casos borde
- Producto inexistente al ejecutar: se descarta sin reintentar.
- Dos workers toman el mismo job.
- Tienda desconocida: falla directo, sin reintentos.
- API lenta que supera el tiempo del job.

## Criterios de éxito
- **CE-001**: N jobs con API intermitente terminan con ≤ 1 publicación por (producto, tienda).
- **CE-002**: Ejecutar el mismo job dos veces deja 1 fila y 1 identificador externo.
- **CE-003**: Con la API caída el job agota 4 intentos y queda `failed`.

## Supuestos y fuera de alcance
- La "API" del marketplace es una clase local que falla al azar.
- Fuera de alcance: Horizon (paso 6), rate limiting (extra), UI, marketplace real.
