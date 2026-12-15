# Implementación Java de ONCF

Implementación de la especificación **1.0.0-draft.3**, con Java 21, Spring Boot
3.5.16 y Maven Wrapper. El protocolo es obra de Rafael Pastor
([oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)); las especificaciones
siguen bajo [CC BY 4.0](../../LICENSE). Este documento describe el código añadido.

## Compilar y ejecutar

Configura `JAVA_HOME` con un JDK 21. El wrapper descarga Maven 3.9.9 si hace falta.
Ejecuta los comandos de esta guía desde `implementations/java`:

```powershell
cd implementations/java
.\mvnw.cmd verify
$env:ONCF_DOMAIN = 'mi-sitio.example'
$env:ONCF_ADMIN_TOKEN = '<secreto-aleatorio-largo>'
java -jar target/oncf-server-1.0.0-draft.3.jar
```

En Linux/macOS utiliza `sh mvnw verify`. Para desarrollo también puedes usar
`mvn spring-boot:run`. El servicio escucha en el puerto 8080. Discovery y los
ocho endpoints ONCF usan las rutas estándar de SPECIFICATION.md.

En producción publica el servicio mediante HTTPS con un proxy inverso. La URL
pública de discovery debe ser `https://<ONCF_DOMAIN>/.well-known/oncf.json`.
Protege `/admin/oncf/**` con el token y con acceso de red administrativo.
HTTP en localhost sirve para desarrollo; los accesos salientes a peers siempre
usan HTTPS y validación de certificados. No se descargan imágenes, vídeos ni
destinos de enlaces.

También se incluye `Dockerfile` y `compose.yml`:

```sh
ONCF_DOMAIN=mi-sitio.example ONCF_ADMIN_TOKEN='<secreto>' docker compose up --build
```

El contenedor ejecuta el JAR sin privilegios y conserva la base en un volumen.
La construcción Docker ejecuta las pruebas; el contenedor necesita el proxy HTTPS.
Compose usa la raíz del repositorio como contexto para incluir los vectores
compartidos. Para construir directamente desde la raíz usa
`docker build -f implementations/java/Dockerfile .`.

## Configuración

| Variable / propiedad | Uso |
| --- | --- |
| `ONCF_DOMAIN` | Dominio propio en minúsculas y forma IDNA ASCII, sin puerto |
| `ONCF_ADMIN_TOKEN` | Bearer token de integración; si está vacío, administración devuelve 404 |
| `ONCF_KEY_ID` | Identificador de la clave de firma, por defecto `ed25519-1` |
| `ONCF_PRIVATE_KEY` | Clave Ed25519 PKCS#8, Base64URL sin padding |
| `ONCF_PUBLIC_KEY` | Clave pública Ed25519 de 32 bytes, Base64URL sin padding |
| `ONCF_DATABASE_URL` | Por defecto `jdbc:h2:file:./data/oncf;DB_CLOSE_ON_EXIT=FALSE` |
| `ONCF_DATABASE_USER`, `ONCF_DATABASE_PASSWORD` | Credenciales de la base |
| `ONCF_AUTOMATIC_FEDERATION` | Aceptar nuevas solicitudes; no aprueba ninguna automáticamente |
| `PORT` | Puerto HTTP local, por defecto 8080 |
| `oncf.requests-per-minute` | Límite por dominio autenticado; por defecto 600 |
| `oncf.contact-emails`, `oncf.languages` | Contactos y lista orientativa de idiomas |
| `oncf.capabilities.<nombre>` | Capacidades globales; las dos obligatorias siempre son true |

Si no proporcionas claves, el servicio genera un par y lo conserva en la base.
Respalda y protege ese volumen: contiene la identidad privada, datos de comentarios
y configuración local. No uses las claves de TEST_VECTORS.json para operar un nodo.
No cambies de dominio sobre una base existente: crea una identidad y base separadas.

Las imágenes, vídeos, enlaces, ediciones y votos están habilitados por defecto;
los enlaces a perfiles están deshabilitados. Se puede desactivar cualquier
capacidad opcional. Los recursos no admitidos se omiten, sin rechazar el comentario.
El contenido se almacena como texto plano, sin interpretarlo como HTML o Markdown.

`server.forward-headers-strategy` vale `none`: los encabezados de forwarding no
pueden falsificar la IP de origen. Si hay proxy y se usan allowlists, configura
Tomcat con las IP concretas de proxies de confianza (`server.tomcat.remoteip.*`)
y cambia la estrategia a `native`. No confíes en todos los proxies.

## Acuerdo bilateral manual

Todas las llamadas siguientes usan `Authorization: Bearer <ONCF_ADMIN_TOKEN>`
y `Content-Type: application/json`. Son una API local de integración, fuera del
protocolo ONCF. Los dominios son variables de ruta. Los UUID de ejemplo tienen
formato v4: en una relación real deben ser nuevos y acordados por ambos lados.

1. Ambos administradores verifican discovery y acuerdan las reglas de las dos
   direcciones. Registran el mismo `agreement_id` en cada nodo:

```http
POST /admin/oncf/peers/otro-sitio.example/rules

{
  "agreement_id": "550e8400-e29b-41d4-a716-446655440070",
  "links": {
    "links_to_original_comment": false,
    "links_to_original_website": true,
    "links_to_original_author_profile": false
  },
  "source_ips": [],
  "ip_scope": []
}
```

`links` describe lo que **este sitio** mostrará para ese peer. Los tres valores
son obligatorios y no pueden superar las ofertas globales. El otro sitio registra
sus propias reglas de visualización. Una lista `source_ips` vacía no restringe IPs;
si contiene IPs o redes CIDR, se aplica a comentarios, actualizaciones, borrados,
skips y lotes. `ip_scope` puede añadir `health`, `control` o `federation-requests`.
Ningún mensaje remoto instala esas reglas.

2. Registran también el mismo `relationship_id` y activan la recepción en ambos:

```http
POST /admin/oncf/peers/otro-sitio.example/activate

{
  "relationship_id": "550e8400-e29b-41d4-a716-446655440071",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440070"
}
```

3. En cada sitio ejecutan `POST /admin/oncf/peers/otro-sitio.example/enable-outgoing`
   con `{}`. El servicio obtiene health firmado y solo habilita el envío cuando
   coinciden autorización y ambos IDs. Una pausa saliente del otro sitio no bloquea
   nuestra salida. La falta de aceptación entrante sí detiene nuevas operaciones,
   con la excepción del borrado.

Cambiar reglas de una relación activa requiere revocarla y renovar el acuerdo con
nuevos IDs. `POST .../revoke` con `{}` retira el consentimiento local inmediatamente.
Conserva el historial y cualquier negociación saliente pendiente de reconciliación.
La activación manual rechaza negociaciones entrantes provisionales y exige resolver
las salientes antes de reemplazar una relación. No reinicia las secuencias.

## Negociación mediante ONCF

1. El administrador de A inicia `POST /admin/oncf/requests/b.example/start`.
   La intención y el mensaje original quedan guardados antes del primer envío.
2. B consulta `GET /admin/oncf/negotiations`. Ambos administradores acuerdan
   y registran las reglas anteriores con el mismo UUID.
3. B aprueba mediante
   `POST /admin/oncf/negotiations/a.example/<request-id>/accept`, cuerpo
   `{"agreement_id":"<UUID-acordado>"}`. Para rechazar usa `/reject`, cuerpo `{}`.
   La aprobación sigue siendo provisional.
4. A consulta `GET /admin/oncf/outgoing_intents` hasta recibir la aceptación
   verificada. Su administrador confirma con
   `POST /admin/oncf/requests/b.example/confirm`. A prepara duraderamente su recepción
   antes de encolar la confirmación y mantiene pausado su envío.
5. Tras verificarse la confirmación, A ejecuta `enable-outgoing`, que exige además
   health firmado y coincidente. B también comprueba health antes de transmitir.

El polling reutiliza el cuerpo e ID originales y respeta el `retry_after` firmado.
La confirmación perdida se reintenta con su ID original. Ningún resultado histórico
restaura permisos revocados. La preparación expira al plazo original salvo que se
haya verificado la confirmación; tras entrega incierta se reconcilia con el resultado
firmado, health actual y consentimiento local todavía válido.

Para retirar una solicitud sin confirmación en curso, usa
`POST /admin/oncf/requests/<peer>/cancel`. Confirmación y cancelación no se emiten
concurrentemente. Si la confirmación ya se transmitió, revoca localmente y resuelve
con el administrador remoto si ganó la confirmación. `/requests/<peer>/resolve`
elimina una intención local solo cuando se conoce un estado terminal firmado.
Un cambio de `automatic-federation` no interrumpe solicitudes ya admitidas.

## Integrar comentarios locales

Encola una creación por receptor mediante `POST /admin/oncf/outbox/<peer>`:

```json
{
  "operation": "create",
  "comment_id": "comentario-1@mi-sitio.example",
  "comment": {
    "id": "comentario-1@mi-sitio.example",
    "original_domain": "mi-sitio.example",
    "news_url": "https://noticias.example/articulo?utm_source=web",
    "author_id": "identificador-opaco",
    "author_name": "Autora",
    "content": "Un comentario.\nSe conservan los saltos de línea.",
    "published_at": "2026-12-15T10:00:00Z",
    "language": "es"
  }
}
```

No envíes `sequence`: se asigna atómicamente justo antes de transmitir por primera
vez. Puedes aportar un UUID v4 `operation_id` o dejar que el servidor lo genere.
Conserva el ID devuelto para consultar la cola. La versión se añade automáticamente.
Para ediciones usa `operation: update`, `update_type: content`, y un `comment` con
`id`, `updated_at` y los campos mutables que quieras cambiar. Para votos usa
`update_type: votes` con `upvotes` y/o `downvotes`. Para borrar o recuperar un hueco
usa `operation: delete` o `skip`, sin `comment`.

El worker valida health antes de cada intento ordinario, por lo que supera la
frecuencia mínima recomendada de 15 minutos mientras hay tráfico. Los IDs y datos
de una transmisión no cambian. Las autenticaciones de transporte sí son nuevas.
La cola respeta pausas, capacidades, 202/429 y backoff; detiene cambios posteriores
de un comentario con un hueco pendiente. Un fallo de health conserva los cambios.

Después de siete días, el estado `recovery_required` detiene reintentos rutinarios.
`POST /admin/oncf/outbox/<peer>/<operation-id>/recover` permite reintentar explícitamente
el mensaje original. También puedes encolar skip o delete; su éxito finaliza y
elimina los payloads abandonados que cubren. Un skip exige que el receptor ya haya
consumido la creación. No se renumeran operaciones transmitidas.

Si una operación recibió un rechazo permanente **antes de su admisión**, puedes
corregirla en su secuencia no reservada mediante
`POST /admin/oncf/outbox/<peer>/<id>/replace`, cuerpo
`{"pre_admission_rejection":true,"operation":{...operación corregida sin sequence...}}`.
El servicio crea otro ID y conserva esa secuencia. La marca confirma que el
administrador comprobó que el rechazo ocurrió antes de admisión; no la uses para
un rechazo al procesar una actualización ya admitida. En ese caso usa skip o
continúa con la secuencia siguiente. Las reservas existentes no se reasignan.

## Administración y datos

| Acción | Ruta y cuerpo |
| --- | --- |
| Consultar estado | `GET /admin/oncf/{peers,negotiations,outgoing_intents,outbox,operations,comments}` |
| Pausar salida | `POST /admin/oncf/peers/<peer>/pause`, `{}` |
| Reanudar salida | `POST /admin/oncf/peers/<peer>/enable-outgoing`, `{}` |
| Cambiar aceptación entrante | `POST /admin/oncf/peers/<peer>/acceptance`, `{"accepting":false}` |
| Bloquear/desbloquear autor | `POST /admin/oncf/blocks`, `{"domain":"peer.example","author_id":"opaque","blocked":true}` |
| Retirar consentimiento | `POST /admin/oncf/peers/<peer>/revoke`, `{}` |

El bloqueo se aplica por dominio y autor. Una creación suprimida y sus actualizaciones
devuelven el mismo accepted/success que una creación visible. No existe una API
remota que revele la moderación. Los borrados y skips no se someten al bloqueo.

Los comentarios recibidos están disponibles para la aplicación anfitriona mediante
la API administrativa o `Store`. La presentación es responsabilidad de esa aplicación:
texto plano escapado, atribución con dominio, enlaces pactados cuando exista destino
y marcador de padre borrado. Los enlaces a perfiles requieren un resolver acordado
manualmente; nunca se construyen a partir del author_id por inferencia. ONCF no
define un frontend, usuarios locales ni transporte de correo administrativo.

## Persistencia y arquitectura

`Store` usa una transacción JDBC y bloqueo de fila para serializar comentarios,
negociación y administración. La base H2 en disco conserva el estado entre arranques.
Secciones diferentes guardan contenido visible, payloads pendientes, tombstones,
reservas, fingerprints, resultados técnicos, reglas, nonces y cola saliente. Los
registros permanentes de resultados no incluyen contenido ni atribución, contactos
o URLs de presentación. Borrar elimina el contenido actual y todos los payloads
pendientes afectados; conserva las reservas y resultados mínimos requeridos.

El almacenamiento utiliza un documento transaccional único para facilitar una
referencia ejecutable y auditable. Su coste crece con el historial permanente y
serializa la escritura de todos los peers. Para un despliegue de gran volumen,
sustituye `Store` por tablas e índices por comentario/operación conservando los mismos
límites transaccionales. El worker está diseñado para una instancia activa; no
ejecutes varios workers sobre la misma base sin incorporar leases distribuidos.
El borrado lógico no es borrado seguro de páginas antiguas del motor, backups o logs:
la política de mantenimiento y retención física corresponde al operador.

`PublicHttp` valida las direcciones DNS en el establecimiento de conexión y conserva
la validación TLS del hostname. Rechaza destinos privados y especiales, redirecciones,
query/fragment y respuestas de más de 1 MiB. No usa proxy HTTP implícito. Un destino
que solo funciona mediante redirección debe corregir su discovery o endpoint.

## Claves y rotación

El material externo se configura con `ONCF_PRIVATE_KEY` y `ONCF_PUBLIC_KEY`; debe
corresponder al mismo par. Se pueden publicar claves previas mediante
`oncf.additional-public-keys`, lista de mapas con `key_id`, `algorithm`, `public_key`,
`status` y `created_at`. Los nombres de esos campos usan guiones bajos, como en ONCF.
Durante una rotación publica ambas, mantén la anterior `rotating` durante siete días
y después publícala como `revoked`. Cambia también `ONCF_KEY_ID` al activar la nueva.
Los receptores refrescan discovery cada quince minutos y ante un key_id desconocido;
rechazan cambios del material bajo un ID existente y no rehabilitan claves revocadas.

`org.oncf.KeyTool` genera pares offline. Con argumentos
`<domain> <old-key-id> <new-key-id>` y `ONCF_PRIVATE_KEY` genera también la declaración
de transición firmada por la anterior. Puede ejecutarse desde el IDE o usando el
classpath de compilación. Su salida contiene el secreto nuevo: guárdalo de forma
protegida. La especificación no fija el contenedor ni la serialización de esa
declaración: esta utilidad usa `ONCF-KEY-TRANSITION-V1`, LF y JSON canónico ONCF sin
el campo `signature`, y debe coordinarse con el peer por el canal administrativo.
No presupone un endpoint de transición estándar. Si se pierde o compromete una
clave, detén envíos y revalida el dominio con cada administrador antes de confiar
en el reemplazo. La configuración de secretos y ese proceso son administrativos.

## Verificación

`mvn verify` ejecuta pruebas de los fingerprints y de todas las firmas oficiales,
los 16 escenarios de FEDERATION_SCENARIOS.json, secuencias, expiración, borrados,
moderación, capacidades, lotes, autorización, IPs, nonces, respuestas firmadas,
manipulaciones del transporte y cola saliente. El reloj se congela para las fixtures.
`mvn fmt:format` aplica el formato Java y `mvn fmt:check` lo comprueba.

El JAR incluye la aplicación y sus dependencias. Esta implementación no es una
certificación de interoperabilidad: debe contrastarse con un peer independiente
antes de afirmar interoperabilidad en producción. Docker necesita validación en
un host con Docker disponible. El script documental `node ../../scripts/verify-docs.mjs`
es independiente de la suite Java; en este checkout falla por la ausencia previa
del archivo histórico `versions/0.2.0/README.md` y su directorio.
