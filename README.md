# JisanAreas

Librería (virion / paquete Composer) para **PocketMine-MP 5.x** (PHP 8.1+) que gestiona **áreas 3D** con prioridades,
permisos, miembros, propiedades libres y consultas rápidas. La usan otros plugins; cada plugin tiene **su propio**
`AreaService` (su almacenamiento, sus permisos registrados y sus hooks), así que dos plugins nunca se mezclan.

- Namespace: `rubenjisan\JisanAreas` (PSR-4, `src/rubenjisan/JisanAreas/`)
- Sin dependencias en tiempo de ejecución. **libasynql es opcional** y solo hace falta para `DatabaseStorage`.
- Todo se usa desde el hilo principal. Las áreas viven en memoria; el almacenamiento solo carga al inicio y guarda cambios.

## Instalación

**Composer** (en el plugin dueño): `composer require rubenjisan/jisanareas` (repositorio privado/VCS) y, si usas base de datos,
`composer require poggit/libasynql` en tu plugin. **Virion**: `virion.yml` incluido (`antigen: rubenjisan\JisanAreas`).
La librería no registra nada hasta que tu plugin llama a `AreaService::create($this)->...->build()` en `onEnable`.

## Inicio rápido

```php
use rubenjisan\JisanAreas\{Area, AreaPermission, AreaService};

protected function onEnable() : void{
    $this->areas = AreaService::create($this)
        ->registerPermission("mochilas.abrir", true)          // permisos propios: ANTES de build()
        ->setBypass(fn(Player $p) => $p->hasPermission("mi.admin"))
        ->build();                                            // carga areas.yml del plugin_data de ESTE plugin

    $this->areas->enableListener();                           // protección lista para usar (opcional)

    Area::builder()->setId("spawn")->setName("Spawn")
        ->setPositions($pos1, $pos2)                          // dos Location, cualquier orden
        ->setPriority(10)->setOwner($uuid)
        ->setPermission(AreaPermission::BLOCK_BREAK, false)
        ->addMember($otroUuid, [AreaPermission::BLOCK_BREAK => true])
        ->setProperty("faccion", "rojos")
        ->register($this->areas);
}

if(!$this->areas->can($player, $pos, AreaPermission::BLOCK_PLACE)){ /* ... */ }
```

`can()` es **solo lectura**: no cancela eventos ni envía mensajes.

## Resolución de permisos (regla única)

`can($sujeto, $pos, $permiso)`:

1. **Bypass global** (`setBypass`) → permitido.
2. Se toman las áreas que contienen la posición, ordenadas por **prioridad desc → menor volumen → orden de inserción**.
3. En cada área, el **primer estado que no sea INHERIT** decide, en este orden:
   1. entrada **explícita del miembro** para ese permiso,
   2. **propietario** → ALLOW (desactivable con `setOwnerBypass(false)`),
   3. **permiso general** del área.
4. Si el área da INHERIT y tiene **padre** (`setParent`), se repiten los pasos 3.1–3.3 con el padre (y el padre del padre)
   **antes** de pasar al área siguiente. Los ciclos se rechazan al asignar el padre.
5. Si ninguna área decide → **valor por defecto** del permiso (`setDefaultPolicy`, por defecto ALLOW; `registerPermission($id, $default)` para los propios).

`getEffectiveValue()` devuelve el estado final **y qué área decidió** (null si fue el valor por defecto o el bypass).
El sujeto puede ser un `Player` o un id (string); el id persistente por defecto es el **UUID** (`getUniqueId()->toString()`),
configurable con `setPlayerIdResolver()`.

### Permisos predefinidos (`AreaPermission`)

`block.break`, `block.place`, `block.interact`, `container.open`, `entity.interact`, `attack.player` (PvP), `attack.entity`,
`damage.receive`, `item.drop`, `item.pickup`, `area.enter`. Formato de un id: minúsculas, dígitos y `_` separados por puntos.
Usar un permiso no registrado lanza `UnknownPermissionException`. `area.enter` no tiene evento asociado (no hay seguimiento de
movimiento): consúltalo con `can()` desde tu lógica.

### Condiciones por lambda

```php
$area->setPermissionCondition(AreaPermission::BLOCK_BREAK,
    fn(?Player $player, string $subjectId, Area $area, string $perm) : bool => esDeNoche());
```

Si devuelve `false`, las reglas **explícitas** de ese permiso en esa área (miembro y general) se saltan (cuentan como INHERIT).
El bypass del propietario no depende de la condición. **Las lambdas no se persisten**: vuelve a asignarlas al cargar.

## Áreas

- **El id es opcional** (`setId()`): si no lo defines (o pasas `null` / `""`) la librería genera uno al construir el área, con el
  formato `area_` + 16 hexadecimales aleatorios (ej. `area_9f3a1c7be2d04a68`). Recupéralo con `$area->getId()`, con el `$onSuccess`
  de `register()` o con el `onSuccess` del modo creación. Cada `build()` sin id genera uno nuevo. Si necesitas ids legibles o
  predecibles (ej. `claim_<jugador>`), sigue usando `setId()`. El constructor directo `new Area($id, ...)` sigue exigiendo id.
- Límites enteros **inclusivos**; pos1/pos2 en cualquier orden (se normalizan, `floor` de cada coordenada).
- `setIgnoreY(true)`: todo el alto (la contención ignora Y). `setWorldWide(true)`: **todo el mundo**, sin límites y sin indexar por chunk.
- Propiedades libres (`setProperty`): `string|int|float|bool` y arrays de esos; lo demás lanza `InvalidPropertyException`.
- **Regla de argumentos vacíos**: `null` o `""` no hacen nada y conservan el valor; `0`, `0.0`, `false` y `[]` son válidos; un valor
  presente pero inválido (p. ej. prioridad `"abc"`) lanza `InvalidArgumentException`. Para quitar valores hay métodos explícitos
  (`clearOwner`, `removeMember`, `removePermission`, `removeProperty`, `clearParent`).
- Un `Area` se **muta directamente**; si está registrada, el servicio reindexa solo esa área y la marca para guardar.

## Servicio: consultas

| Método | Notas |
|---|---|
| `getAreaAt(Player\|Position)` / `getAreaAtXYZ(mundo,x,y,z)` | área de mayor prioridad (O(1) promedio) |
| `getAreasAt(...)`, `isInArea(..., ?id)` | todas, ordenadas |
| `can(...)`, `canXYZ(...)`, `getEffectiveValue(...)` | permisos |
| `getAreasInChunk(mundo,cx,cz)` | áreas que tocan ese chunk |
| `getAreasIntersecting(Area)`, `getAreasIntersectingBounds(...)`, `wouldOverlap(...)` | solapes (útil antes de crear) |
| `getAreasByProperty(clave, ?valor)` | **indexada** por propiedad (comparación estricta) |
| `getAreasByOwner`, `getAreasByMember`, `getAreasByWorld`, `getChildren` | recorrido O(n) |
| `addArea`, `addAreas([...])`, `removeArea`, `getArea`, `getAllAreas`, `count` | CRUD (`addAreas` es en lote y atómico); con `onSuccess`/`onFail`, ver abajo |
| `registerPermission`, `getRegisteredPermissions` | permisos propios |
| `onAreaCreate / onAreaRemove / onAreaUpdate / onReady` | hooks con lambdas (también en el builder). Se ejecutan **después** del cambio; una excepción en un hook se captura y se loguea |

Los hooks no cancelan nada. `onAreaCreate` no se dispara al cargar desde disco.

## Reclamos: rechazar solapes (`denyOverlap`) y callbacks `onSuccess` / `onFail`

Pensado para facciones/parcelas: si un jugador intenta reclamar una zona que toca otra ya reclamada, no se crea.

```php
Area::builder()->setId("claim_rojos")->setOwner($uuid)
    ->setSquare($player->getLocation(), 8)          // cuadrado de radio 8 alrededor del jugador (ver abajo)
    ->setDenyOverlap(true)                          // opcional, por defecto false
    ->register($this->areas,
        onSuccess: fn(Area $a) => $player->sendMessage("§aReclamo creado"),
        onFail: function(AreaException $e, ?Area $a) use ($player) : void{
            $player->sendMessage($e instanceof AreaOverlapException
                ? "§cNo se pudo: está dentro de otra área (" . $e->getConflicts()[0]->getId() . ")"
                : "§cNo se pudo: " . $e->getMessage());
        });
```

- Con `setDenyOverlap(true)` (o `addArea($area, denyOverlap: true)`) el área se crea **solo si no se solapa con ninguna ya registrada**,
  ni siquiera parcialmente (dentro, rodeándola, o compartiendo un solo bloque cuentan; adyacentes sin tocar **no**). Se compara también
  la altura. Las áreas de **mundo completo** se ignoran (son "fondo"). La comprobación es en memoria y ocurre **antes** de marcar el
  área para guardar: lo rechazado **nunca llega al YAML ni a la base de datos**.
- **Sin `$onFail`** el fallo lanza una excepción (`AreaOverlapException`, con `getConflicts()`; o `DuplicateAreaException`, etc.).
  **Con `$onFail`** no se lanza: se llama `$onFail(AreaException $motivo, ?Area $area)` y la operación devuelve `false`/`null`.
- Si el servicio aún está cargando (base de datos asíncrona) no puede comprobar solapes y rechaza la creación con `denyOverlap`
  (avisa con "cargando"); sin `denyOverlap` sí deja crear.
- Lambdas: `onSuccess(Area)`; excepciones dentro de ellas se capturan y se loguean.

Dónde hay callbacks:

| Operación | `$onSuccess` recibe | `$onFail` recibe |
|---|---|---|
| `AreaBuilder::register($svc, $onSuccess, $onFail)` → `?Area` | `Area` | `AreaException, ?Area` |
| `AreaService::addArea($area, $denyOverlap, $onSuccess, $onFail)` → `bool` | `Area` | `AreaException, Area` |
| `AreaService::addAreas($areas, $denyOverlap, $onSuccess, $onFail)` → `bool` (atómico; también valida solapes **entre** las del lote) | `list<Area>` | `AreaException, ?Area culpable` |
| `AreaService::removeArea($area, $onSuccess, $onFail)` → `bool` | `Area` borrada | `AreaException, ?Area` (no existe) |
| `AreaService::saveAsync($onSuccess, $onFail)` | — (todo lo pendiente quedó **escrito**) | `Throwable` |
| `AreaService::reload($onSuccess, $onFail)` | `AreaService` (terminó de cargar) | `Throwable` |
| `AreaServiceBuilder::onReady / onLoadFail` (carga inicial) | `AreaService` | `Throwable` |
| `CreationMode::onSuccess / onFail` (creación por defecto) | `Area` | `AreaException, ?Area` |
| `CreationMode::onPos1` (al elegir pos1) | `Player, Location` | — |

Las operaciones en memoria (crear/borrar) son **síncronas**: sus callbacks se ejecutan en el acto. Lo asíncrono es la **persistencia**
con base de datos: para saber cuándo quedó escrita usa `saveAsync($onSuccess, $onFail)`; la carga inicial y `reload()` también son
asíncronas con base de datos y avisan por sus lambdas.

## Área cuadrada por radio (`setSquare`)

```php
Area::builder()->setId("claim")->setSquare($player->getLocation(), 10)          // lado 21: de x-10 a x+10 y de z-10 a z+10
Area::builder()->setId("cubo")->setSquare($location, 10, verticalRadius: 5)     // cubo: también de y-5 a y+5
```

El radio N da un cuadrado de **2N+1** bloques de lado (el bloque del centro incluido; `floor` de las coordenadas del Location);
N = 0 es una sola columna. Por defecto cubre **todo el alto** (equivale a `setIgnoreY(true)`); con `verticalRadius` es un cubo.
Toma el mundo del Location y reemplaza cualquier pos1/pos2/límites definidos antes. Un radio negativo lanza `InvalidArgumentException`;
`null` no hace nada.

## Listener de protección (`enableListener`)

```php
$this->areas->enableListener();                                        // todos los permisos con evento
$this->areas->enableListener([AreaPermission::BLOCK_BREAK]);           // solo algunos
$this->areas->enableListener()->override(AreaPermission::BLOCK_BREAK,
    function(BlockBreakEvent $e, AreaService $areas) : void{
        if(!$areas->can($e->getPlayer(), $e->getBlock()->getPosition(), AreaPermission::BLOCK_BREAK)){
            $e->cancel();
            $e->getPlayer()->sendMessage("§cZona protegida");
        }
    });
```

Sin llamar a `enableListener()` la librería no registra **ningún** evento. Solo se registra un handler por clase de evento
necesaria; cada handler sale en O(1) si el mundo no tiene áreas. Prioridad `HIGH`, ignora eventos ya cancelados.
`override($permiso, $lambda)` **reemplaza por completo** el manejo por defecto de ese permiso; `removeOverride()` lo restaura.

| Permiso | Evento | Se comprueba |
|---|---|---|
| `block.break` | `BlockBreakEvent` | jugador, bloque |
| `block.place` | `BlockPlaceEvent` | jugador, **cada** bloque de la transacción |
| `block.interact` / `container.open` | `PlayerInteractEvent` (clic derecho en bloque) | contenedor si el bloque tiene `Container` |
| `entity.interact` | `PlayerEntityInteractEvent` | jugador, posición de la entidad |
| `attack.player` / `attack.entity` | `EntityDamageByEntityEvent` | atacante, posición de la víctima |
| `damage.receive` | `EntityDamageEvent` | víctima jugador (**toda** causa: un DENY cancela también caída/vacío) |
| `item.drop` / `item.pickup` | `PlayerDropItemEvent` / `EntityItemPickupEvent` | jugador |

## Modo creación (`enableCreationMode`)

```php
$this->areas->enableCreationMode($player, false, Area::builder()->setId("granja")->setPriority(5)->setOwner($uuid))
    ->onCreate(function(Player $p, AreaBuilder $b, Location $pos1, Location $pos2) : void{
        $b->setName("Granja de " . $p->getName())->register($this->areas);
        $p->sendMessage("Área creada");
    });
```

El **siguiente bloque que el jugador rompa es pos1** y **el siguiente es pos2** (el bloque no se destruye: el evento se cancela
a prioridad LOWEST). Al elegir pos2 se crea el área con los datos del builder más esos límites, o se ejecuta `onCreate` si lo
definiste (recibe el builder ya con los límites). La sesión es de un solo uso.

- `$fullHeight = true`: las Y se fijan al **mínimo y máximo reales del mundo** (`World::getMinY()` y `getMaxY() - 1`).
- `->onPos1(fn(Player $p, Location $pos1): void)` se ejecuta cada vez que el jugador elige pos1 (para mostrar un mensaje, una partícula, etc.).
- Sin `onCreate` el área se registra por defecto (respetando `setDenyOverlap()` del builder de datos); `->onSuccess(fn(Area))` y
  `->onFail(fn(AreaException, ?Area))` reciben el resultado. Sin `onFail`, un fallo (solape, id duplicado...) se avisa en consola y no se crea.
- Si pos2 cae en otro mundo que pos1, ese golpe se toma como nueva pos1.
- `disableCreationMode($player)` cancela la sesión; también se limpia al salir el jugador.

## Persistencia

Por defecto `areas.yml` en el `plugin_data` **del plugin dueño** (escritura atómica). Para base de datos (SQLite o MySQL con libasynql):

```php
// libasynql::create exige al menos un archivo .sql en los resources de TU plugin. Para JisanAreas basta uno mínimo por dialecto:
//   resources/sqlite.sql  ->  contiene solo la línea:  -- #! sqlite
//   resources/mysql.sql   ->  contiene solo la línea:  -- #! mysql
$connector = libasynql::create($this, $this->getConfig()->get("database"), ["sqlite" => "sqlite.sql", "mysql" => "mysql.sql"]);
$dialect = strtolower((string) $this->getConfig()->getNested("database.type")) === "mysql" ? DatabaseStorage::MYSQL : DatabaseStorage::SQLITE;

$this->areas = AreaService::create($this)
    ->setStorage(DatabaseStorage::create($connector, $dialect, "mi_plugin_"))   // prefijo opcional
    ->build();
```

El `DataConnector` lo crea y lo cierra **tu** plugin (cierra en `onDisable`, después de que JisanAreas haya guardado).
JisanAreas carga sus propios queries (embebidos en código) sobre ese conector.

- Prefijo de tablas configurable (por defecto derivado del nombre del plugin). Tablas `{prefijo}areas` y `{prefijo}area_members`;
  permisos y propiedades en JSON. Un mismo conector admite una `DatabaseStorage` por prefijo.
- **Nunca se bloquea el hilo principal** en operación normal: los cambios se acumulan ("sucios") y una **sola tarea** por servicio
  guarda cuando pasó `setSaveDebounce()` sin cambios (5 s YAML / 2 s DB; con tope si hay cambios continuos). En DB se guardan lotes de
  `setBatchSize()` operaciones (50), serializados y por fases para que el orden sea correcto aunque MySQL use varios workers.
- Al desactivar el plugin dueño (`PluginDisableEvent`) se guarda todo lo pendiente (esto sí espera, una vez) y se libera el servicio.
  **No** se cierra el `DataConnector`: es de tu plugin.
- Si la carga falla (YAML corrupto, tabla inaccesible) el servicio arranca vacío y **desactiva el guardado** para no pisar datos
  que no pudo leer. Un área inválida se omite con una advertencia y no tumba a las demás.
- `save()` (bloqueante), `saveAsync($onSuccess, $onFail)`, `flush()`, `reload($onSuccess, $onFail)`.
- Mientras carga (DB, asíncrona) lo que hagas en memoria manda sobre lo cargado.

## Rendimiento

Índice por mundo y por chunk (clave entera), con áreas "grandes" (más de 256 chunks por defecto, configurable) y de mundo completo
en una lista aparte y una caché acotada (4096 chunks, FIFO) de candidatas ya fusionadas y ordenadas. Consulta O(1) promedio + O(k)
con k = áreas candidatas del chunk; reindexar un área solo toca esa área. Cargas masivas con `addAreas()` (una sola invalidación).

Medido con `php bench/benchmark.php` (PHP 8.3 CLI, sin servidor ni JIT, incluye el costo del propio bucle de medición; las cifras varían ±30 % entre corridas):

| Áreas | can() en parcela | can() en hueco | chunk sin áreas | otro mundo | carga en lote |
|---|---|---|---|---|---|
| 100 | ~0.8 µs | ~0.25 µs | ~0.19 µs | ~0.09 µs | 0.3 ms |
| 1 000 | ~0.9 µs | ~0.4 µs | ~0.19 µs | ~0.09 µs | 4 ms |
| 10 000 | ~1.0 µs | ~0.6 µs | ~0.19 µs | ~0.09 µs | 63 ms |
| 100 000 | ~1.6 µs | ~1.5 µs | ~0.18 µs | ~0.09 µs | 1.8 s (≈240 MB) |

Reindexar un área tras cambiar sus límites: ~0.04 ms. Son cifras de la librería sola, útiles para ver cómo escala, no una garantía del servidor.

## Tests

`php tests/run.php` (95 tests) ejecuta la suite sin dependencias (usa un mini-sustituto de PHPUnit y stubs mínimos de PocketMine);
con `composer install` se usa PHPUnit real (`vendor/bin/phpunit`, ver `phpunit.xml`). Los tests de `DatabaseStorage` usan el parser
real de libasynql sobre SQLite y se activan con `LIBASYNQL_SRC=<ruta a libasynql/src>` o con libasynql instalado.

## Excepciones

`AreaException` (base) → `InvalidAreaException`, `DuplicateAreaException`, `AreaOverlapException`, `UnknownPermissionException`, `InvalidPropertyException`,
`StorageException`. Los mensajes incluyen el id del área y el campo inválido.
