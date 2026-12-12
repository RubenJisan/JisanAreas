# JisanAreas — Manual de uso y especificaciones

**Librería para PocketMine-MP 5.x (PHP 8.1+)** · Namespace `rubenjisan\JisanAreas` · Versión 1.0.0

Este documento tiene dos partes: el **manual de uso** (cómo se usa, con recetas) y las **especificaciones** (cómo se comporta exactamente, formatos, límites y garantías). El README del proyecto es un resumen; este manual es la referencia completa.

---

## Índice

1. [Qué es JisanAreas](#1-qué-es-jisanareas)
2. [Instalación](#2-instalación)
3. [Conceptos básicos](#3-conceptos-básicos)
4. [Inicio rápido](#4-inicio-rápido)
5. [Áreas (`Area` y `AreaBuilder`)](#5-áreas-area-y-areabuilder)
6. [El servicio (`AreaService`)](#6-el-servicio-areaservice)
7. [Permisos y resolución](#7-permisos-y-resolución)
8. [Listener de protección (`enableListener`)](#8-listener-de-protección-enablelistener)
9. [Modo creación (`enableCreationMode`)](#9-modo-creación-enablecreationmode)
10. [Reclamos: `denyOverlap` y `setSquare`](#10-reclamos-denyoverlap-y-setsquare)
11. [Callbacks `onSuccess` / `onFail` y hooks](#11-callbacks-onsuccess--onfail-y-hooks)
12. [Almacenamiento y persistencia](#12-almacenamiento-y-persistencia)
13. [Ciclo de vida](#13-ciclo-de-vida)
14. [Rendimiento](#14-rendimiento)
15. [Excepciones](#15-excepciones)
16. [Recetas](#16-recetas)
17. [Preguntas frecuentes y solución de problemas](#17-preguntas-frecuentes-y-solución-de-problemas)
18. [Limitaciones conocidas](#18-limitaciones-conocidas)
19. [Pruebas](#19-pruebas)
20. [Apéndices](#20-apéndices)

---

## 1. Qué es JisanAreas

Una librería (virion / paquete Composer) que gestiona **áreas 3D** en los mundos de PocketMine:

- Cada área es una región con **propietario, miembros, permisos, propiedades libres, prioridad y padre opcional**.
- Responde a "¿puede este jugador hacer X aquí?" en **microsegundos**, sin importar cuántas áreas existan.
- Puede **proteger** el mundo con listeners ya hechos (opcional) o dejarte consultar `can()` desde tu propia lógica.
- **Guarda** en YAML o en base de datos (SQLite/MySQL con libasynql), sin bloquear el hilo principal en operación normal.
- Incluye utilidades para **reclamos** (facciones, parcelas): rechazar solapes, área cuadrada por radio y modo de creación por bloques.

**Aislamiento por plugin.** Cada plugin que la use crea **su propio** `AreaService`, con su propio almacenamiento (en su `plugin_data`), sus permisos registrados y sus hooks. Dos plugins nunca se mezclan.

**Qué NO hace** (por diseño): no mueve ni vigila jugadores (no hay eventos de entrada/salida de área), no envía mensajes por su cuenta, no define comandos, no incluye GUI ni IA.

---

## 2. Instalación

### Requisitos

| Requisito | Detalle |
|---|---|
| PocketMine-MP | 5.x (API 5.0.0 o superior) |
| PHP | 8.1 o superior |
| libasynql | **Opcional.** Solo si usas `DatabaseStorage` |
| ext-yaml | La trae PocketMine (la usa `YamlStorage`) |

### Con Composer

```bash
composer require rubenjisan/jisanareas
# Solo si vas a usar base de datos:
composer require poggit/libasynql
```

### Como virion

El proyecto incluye `virion.yml` (`antigen: rubenjisan\JisanAreas`, `api: 5.0.0`, `php: 8.1`). Se inyecta con las herramientas habituales de virions (Poggit o tu propio proceso de build).

### Nota sobre libasynql

`DatabaseStorage` es la **única** clase que referencia libasynql. Si usas YAML no necesitas tenerlo instalado.

---

## 3. Conceptos básicos

### Área

Una caja 3D de un mundo. Los límites son **enteros de bloque e inclusivos**: el área `(0,0,0)–(10,10,10)` contiene los bloques de 0 a 10 en cada eje (11 bloques por eje).

Variantes:

| Variante | Qué hace |
|---|---|
| Normal | Caja con X, Y, Z acotados |
| `ignoreY` | Cubre **todo el alto**; los límites Y se ignoran (internamente `PHP_INT_MIN`…`PHP_INT_MAX`) |
| `worldWide` | Cubre **todo el mundo**; sin límites; nunca se indexa por chunk |

### Identificadores

- **Id de área**: string único dentro del servicio (por ejemplo `"spawn"`, `"claim_rojos"`).
- **Id de jugador**: por defecto el **UUID** (`$player->getUniqueId()->toString()`). Se puede cambiar con `setPlayerIdResolver()`. Todas las funciones que reciben "un jugador" aceptan un `Player` **o** directamente su id (string), lo que permite consultar sobre jugadores desconectados.
- **Id de permiso**: minúsculas, dígitos y `_`, separados por puntos. Regex: `^[a-z0-9_]+(\.[a-z0-9_]+)*$`. Ejemplos: `block.break`, `mochilas.abrir`.

### Prioridad

Entero (puede ser negativo). **Mayor número = mayor prioridad.** Si dos áreas se superponen en un punto, gana la de mayor prioridad. Desempates: menor volumen y luego orden de inserción.

### Permisos y estados

Un permiso en un área tiene tres estados (`PermissionState`):

| Estado | Significado |
|---|---|
| `ALLOW` | Permitido |
| `DENY` | Denegado |
| `INHERIT` | "Esta área no decide": se sigue buscando (padre, siguiente área, valor por defecto) |

### Regla de argumentos vacíos (en toda la API)

> Si un método que espera un dato recibe `null` o `""`, **no hace nada** y conserva el valor anterior (o el valor por defecto).
> `0`, `0.0`, `false` y `[]` **son valores válidos**.
> Un valor presente pero inválido (por ejemplo `setPriority("abc")`) lanza `InvalidArgumentException`.

Para **quitar** un valor existen métodos explícitos: `clearName`, `clearOwner`, `removeMember`, `removePermission`, `removeProperty`, `clearParent`, `removePermissionCondition`.

---

## 4. Inicio rápido

```php
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaPermission;
use rubenjisan\JisanAreas\AreaService;

final class MiPlugin extends PluginBase{

    private AreaService $areas;

    protected function onEnable() : void{
        $this->areas = AreaService::create($this)
            ->registerPermission("mochilas.abrir", true)      // permisos propios: ANTES de build()
            ->setBypass(fn(Player $p) : bool => $p->hasPermission("mi.admin"))
            ->build();                                        // carga areas.yml del plugin_data de ESTE plugin

        $this->areas->enableListener();                       // protección lista para usar (opcional)

        Area::builder()
            ->setId("spawn")->setName("Spawn")
            ->setPositions($pos1, $pos2)                      // dos Location, en cualquier orden
            ->setPriority(10)
            ->setPermission(AreaPermission::BLOCK_BREAK, false)
            ->setPermission(AreaPermission::BLOCK_PLACE, false)
            ->register($this->areas);
    }
}

// En cualquier parte de tu lógica:
if(!$this->areas->can($player, $position, AreaPermission::BLOCK_PLACE)){
    $player->sendMessage("No puedes construir aquí");
}
```

Puntos clave:

- `build()` debe llamarse en `onEnable()` (el plugin debe estar habilitado).
- `can()` es **solo lectura**: no cancela eventos ni manda mensajes.
- `enableListener()` es opcional; sin él la librería **no registra ningún evento**.

---

## 5. Áreas (`Area` y `AreaBuilder`)

### 5.1 Crear un área

Hay tres formas de definir los límites en el builder (la última definida gana):

```php
// 1) Dos Location (cualquier orden; floor de cada coordenada; el mundo sale de las Location)
Area::builder()->setId("a")->setPositions($loc1, $loc2);

// 2) Seis enteros + mundo
Area::builder()->setId("b")->setWorld("mundo")->setBounds(0, 0, 0, 100, 255, 100);

// 3) Cuadrado por radio alrededor de una Location (ver sección 10)
Area::builder()->setId("c")->setSquare($location, 10);
```

Luego se registra con `->register($servicio)` (o se obtiene el objeto con `->build()` y se agrega con `$servicio->addArea($area)`).

### 5.2 `AreaBuilder` — referencia

Todos los métodos son encadenables (`self`) y siguen la regla de argumentos vacíos.

| Método | Descripción |
|---|---|
| `setId(?string)` | Id único. **Obligatorio** |
| `setName(?string)` | Nombre legible |
| `setWorld(?string)` | Nombre de carpeta del mundo (necesario con `setBounds`/`setWorldWide`) |
| `setPositions(Location, Location)` | pos1 y pos2 a la vez |
| `setPos1(Location)` / `setPos2(Location)` | Por separado |
| `setBounds(x1,y1,z1,x2,y2,z2)` | Enteros; se normalizan si vienen invertidos |
| `setSquare(?Location, ?int $radius, ?int $verticalRadius = null)` | Cuadrado/cubo por radio |
| `setIgnoreY(?bool)` | Todo el alto |
| `setWorldWide(?bool)` | Todo el mundo |
| `setPriority(int\|string\|null)` | Prioridad (por defecto 0) |
| `setOwner(?string)` | Propietario (id de jugador) |
| `setParent(?string)` | Área padre (herencia de permisos) |
| `addMember(?string $id, array $permisos = [])` | Miembro con permisos propios `[permiso => bool\|PermissionState]` |
| `setPermission(?string, bool\|PermissionState\|null)` | Permiso general del área |
| `setProperty(?string, mixed)` / `setProperties(array)` | Propiedades libres |
| `setPermissionCondition(?string, ?Closure)` | Condición por lambda |
| `setDenyOverlap(?bool)` | Rechazar si se solapa con otra (ver sección 10) |
| `build() : Area` | Valida y construye (no registra) |
| `register(AreaService, ?Closure $onSuccess, ?Closure $onFail) : ?Area` | Construye y registra |

**Validaciones de `build()`**: falta el id, falta el mundo, faltan límites (salvo `worldWide`), `pos1` sin `pos2`, o `pos1`/`pos2` en mundos distintos → `InvalidAreaException` / `InvalidArgumentException` con el motivo.

### 5.3 `Area` — lectura

| Método | Devuelve |
|---|---|
| `getId()`, `getName()`, `getWorld()` | `string`, `?string`, `string` |
| `getMinX/Y/Z()`, `getMaxX/Y/Z()` | `int` |
| `getMin()`, `getMax()` | `[x, y, z]` |
| `isIgnoreY()`, `isWorldWide()` | `bool` |
| `getPriority()` | `int` |
| `getOwner()`, `isOwner($id)` | `?string`, `bool` |
| `getParent()` | `?string` (id del padre) |
| `getCreatedAt()` | `int` (timestamp) |
| `isMember($id)`, `getMembers()` | `bool`, `[id => [permiso => bool]]` |
| `getPermission($perm)` | `PermissionState` del permiso general |
| `getMemberPermission($id, $perm)` | `PermissionState` propio del miembro |
| `getPermissions()` | `[permiso => bool]` |
| `getProperty($clave, $default = null)`, `hasProperty()`, `getProperties()` | propiedades |
| `getPermissionCondition($perm)`, `hasPermissionCondition()`, `getConditionPermissions()` | condiciones |
| `containsXYZ(mundo, x, y, z)` | `bool` — contención exacta, sin asignar memoria |
| `contains(Player\|Position)` | `bool` — usa el mundo y `floor` de las coordenadas |
| `intersects(Area)`, `intersectsBounds(mundo, ...)` | `bool` |
| `getVolume()`, `getChunkCount()` | `int\|float` |

Detalles de comportamiento:

- `getVolume()` de un área `ignoreY` usa `Area::IGNORE_Y_HEIGHT` (1024) como alto, **solo** para el cálculo del volumen (desempate); la contención ignora Y por completo. Un área `worldWide` devuelve `PHP_INT_MAX`.
- `getMinY()`/`getMaxY()` de un área `ignoreY` devuelven `PHP_INT_MIN`/`PHP_INT_MAX`.

### 5.4 `Area` — modificación

Un área **se muta directamente**. Si está registrada en un servicio, cada cambio avisa al servicio (reindexa solo esa área si cambió algo espacial, y la marca para guardar). Todos los setters devuelven `self`.

| Método | Notas |
|---|---|
| `setName`, `clearName` | |
| `setWorld` | Reindexa |
| `setBounds(x1,y1,z1,x2,y2,z2)` | Reindexa; se normalizan; con `ignoreY`/`worldWide` se ignoran los valores que no apliquen |
| `setPriority(int\|string\|null)` | Reindexa (cambia el orden de resolución). Acepta strings numéricos (`"7"`, `"-3"`) |
| `setOwner`, `clearOwner` | |
| `addMember($id, $permisos)` | Si ya existía, **reemplaza** sus permisos |
| `removeMember($id)` | |
| `setMemberPermission($id, $perm, $estado)` | Agrega al miembro si no lo era. `INHERIT` quita la entrada explícita |
| `setPermission($perm, $estado)` | `INHERIT` quita la definición |
| `removePermission($perm)` | |
| `setProperty($clave, $valor)`, `removeProperty` | |
| `setParent($id)`, `clearParent` | Valida que el padre exista y que no haya ciclos |
| `setPermissionCondition($perm, $closure)`, `removePermissionCondition` | No dispara guardado: las lambdas no se persisten |

**Propiedades válidas:** `string`, `int`, `float`, `bool` y arrays (anidados) de esos, con claves `string|int`. Cualquier otro valor (objetos, closures, recursos) lanza `InvalidPropertyException`. `setProperty(clave, null)` no hace nada.

**Si el área ya está en un servicio:** los permisos que uses deben estar **registrados** en él (si no, `UnknownPermissionException`).

**Un área solo puede pertenecer a un servicio a la vez.** Tras `removeArea()` queda libre y se puede volver a agregar.

---

## 6. El servicio (`AreaService`)

### 6.1 Crear el servicio: `AreaServiceBuilder`

```php
$areas = AreaService::create($this)   // $this = tu plugin
    ->setStorage(...)
    ->setDefaultPolicy(true)
    ->setBypass(fn(Player $p) => $p->hasPermission("x.admin"))
    ->build();
```

| Método | Defecto | Descripción |
|---|---|---|
| `setStorage(?AreaStorage)` | `areas.yml` en el dataFolder del plugin | `YamlStorage` o `DatabaseStorage` |
| `setDefaultPolicy(bool\|PermissionState\|null)` | `true` (ALLOW) | Valor de los permisos **predefinidos** cuando ningún área decide. `false` = todo denegado salvo lo que un área permita. `INHERIT` no es válido |
| `setOwnerBypass(?bool)` | `true` | El propietario de un área tiene ALLOW en ella (salvo regla explícita suya) |
| `setBypass(?Closure)` | ninguno | `fn(Player): bool`. Si devuelve `true`, `can()` siempre es `true` para ese jugador |
| `setPlayerIdResolver(?Closure)` | UUID | `fn(Player): string` |
| `setLargeAreaChunkThreshold(?int)` | 256 | Áreas con más chunks no se indexan por chunk (>= 1) |
| `setCacheLimit(?int)` | 4096 | Máx. de chunks cacheados (>= 1) |
| `setSaveDebounce(?float)` | 5 s (YAML) / 2 s (DB) | Segundos sin cambios antes de guardar (>= 0) |
| `setBatchSize(?int)` | 50 | Operaciones máximas por lote en DB (>= 1) |
| `setFailOnMissingWorld(?bool)` | `false` | `true`: crear un área en un mundo inexistente lanza excepción; `false`: solo advierte |
| `registerPermission(?string $id, bool $default = true)` | — | Permiso propio del plugin |
| `onAreaCreate / onAreaRemove / onAreaUpdate / onReady / onLoadFail` | — | Hooks (sección 11) |
| `build() : AreaService` | — | Crea, registra la limpieza automática y **carga** las áreas |

> **Importante:** registra tus permisos propios **antes** de `build()`. Con YAML las áreas se cargan dentro de `build()` y validan sus permisos contra los registrados; un área guardada con un permiso desconocido se omite con una advertencia.

`build()` lanza `InvalidAreaException` si el plugin no está habilitado (hazlo en `onEnable`).

### 6.2 Consultas espaciales

Todas son de solo lectura.

| Método | Descripción |
|---|---|
| `getAreaAt(Player\|Position)` | Área de **mayor prioridad** en esa posición, o `null` |
| `getAreaAtXYZ(mundo, x, y, z)` | Igual, con coordenadas |
| `getAreasAt(Player\|Position)` / `getAreasAtXYZ(...)` | **Todas** las que contienen el punto, ordenadas por prioridad |
| `isInArea(Player\|Position, ?string $idArea = null)` | ¿Está dentro de alguna (o de la indicada)? |
| `hasAreasIn(string $mundo)` | ¿Hay áreas en ese mundo? (descarte rápido) |
| `getAreasInChunk(mundo, cx, cz)` | Áreas que **tocan** ese chunk (por límites reales) |
| `getAreasIntersecting(Area)` | Áreas que se solapan con otra (excluye a la misma) |
| `getAreasIntersectingBounds(mundo, x1,y1,z1,x2,y2,z2)` | Áreas que se solapan con unos límites |
| `wouldOverlap(mundo, x1,y1,z1,x2,y2,z2, ?string $ignoreId)` | ¿Chocaría un área con esos límites? (`$ignoreId` excluye una, útil al redimensionar) |

### 6.3 Búsquedas por dato

| Método | Coste | Descripción |
|---|---|---|
| `getAreasByProperty(string $clave, mixed $valor = null)` | **O(1)** (indexada) | Con `$valor = null`, las que tengan la propiedad con cualquier valor. Comparación **estricta** (`1` ≠ `"1"`) |
| `getAreasByOwner(Player\|string)` | O(n) | |
| `getAreasByMember(Player\|string)` | O(n) | |
| `getAreasByWorld(string)` | O(n) | |
| `getChildren(string $idPadre)` | O(n) | Hijos directos |
| `getArea(id)`, `hasArea(id)`, `getAllAreas()`, `count()` | O(1) | `getAllAreas()` devuelve `[id => Area]` |

### 6.4 CRUD

| Método | Descripción |
|---|---|
| `addArea(Area, ?bool $denyOverlap, ?Closure $onSuccess, ?Closure $onFail) : bool` | Agrega un área |
| `addAreas(iterable, ?bool $denyOverlap, ?Closure $onSuccess, ?Closure $onFail) : bool` | Agrega muchas en lote, **atómico** |
| `removeArea(string\|Area, ?Closure $onSuccess, ?Closure $onFail) : bool` | Borra; `false` si no existe (no lanza) |
| `createArea() : AreaBuilder` | Equivale a `Area::builder()` |

**`addArea` valida**: id único (`DuplicateAreaException`), que el área no pertenezca ya a un servicio, permisos registrados (`UnknownPermissionException`), padre existente, mundo existente (según `setFailOnMissingWorld`) y, si `denyOverlap`, que no se solape.

**`addAreas`** valida **todo** antes de agregar nada (también duplicados dentro del propio lote y, con `denyOverlap`, solapes entre las del lote). Hace una sola invalidación de cachés. Úsalo para importaciones masivas.

**`removeArea`**: los hijos del área borrada quedan sin padre (`onAreaUpdate` con campo `"parent"`). Si borras y vuelves a agregar el mismo id antes de guardar, no se pierde: se guarda como actualización.

### 6.5 Permisos del servicio

| Método | Descripción |
|---|---|
| `registerPermission(string $id, bool $default = true)` | Registra o cambia el valor por defecto de un permiso |
| `isPermissionRegistered(id)` | |
| `getPermissionDefault(id)` | `true` = permitido |
| `getRegisteredPermissions()` | `[id => default]` |
| `can(Player\|string, Position, string $perm)` | `bool` |
| `canXYZ(Player\|string, mundo, x, y, z, $perm)` | `bool` |
| `getEffectiveValue(Player\|string, Position, $perm)` | `Resolution` |
| `getEffectiveValueXYZ(...)` | `Resolution` |
| `subjectId(Player\|string)` | Id persistente del jugador |

Un `Resolution` tiene `->state` (`ALLOW`/`DENY`) y `->area` (el área que decidió; `null` si decidió el valor por defecto o el bypass) y `isAllowed()`.

Usar un permiso **no registrado** lanza `UnknownPermissionException` con el nombre.

### 6.6 Otros

| Método | Descripción |
|---|---|
| `isReady()` | ¿Terminó la carga inicial? |
| `onReady(Closure)` | Ejecuta la lambda al terminar de cargar (de inmediato si ya cargó) |
| `reload(?Closure $onSuccess, ?Closure $onFail)` | Guarda lo pendiente, descarta la memoria y vuelve a cargar |
| `save()` / `saveAsync($onSuccess, $onFail)` / `flush()` | Ver sección 12 |
| `getPlugin()`, `getStorage()` | |
| `getIndexStats()` | Estadísticas del índice (diagnóstico) |
| `shutdown()` | Se llama solo al desactivar el plugin dueño |

---

## 7. Permisos y resolución

### 7.1 Permisos predefinidos (`AreaPermission`)

| Constante | Id | Evento asociado (si usas `enableListener`) |
|---|---|---|
| `BLOCK_BREAK` | `block.break` | `BlockBreakEvent` |
| `BLOCK_PLACE` | `block.place` | `BlockPlaceEvent` |
| `BLOCK_INTERACT` | `block.interact` | `PlayerInteractEvent` |
| `CONTAINER_OPEN` | `container.open` | `PlayerInteractEvent` sobre un bloque con `Container` |
| `ENTITY_INTERACT` | `entity.interact` | `PlayerEntityInteractEvent` |
| `ATTACK_PLAYER` | `attack.player` | `EntityDamageByEntityEvent` jugador → jugador (PvP) |
| `ATTACK_ENTITY` | `attack.entity` | `EntityDamageByEntityEvent` jugador → otra entidad |
| `DAMAGE_RECEIVE` | `damage.receive` | `EntityDamageEvent` a un jugador |
| `ITEM_DROP` | `item.drop` | `PlayerDropItemEvent` |
| `ITEM_PICKUP` | `item.pickup` | `EntityItemPickupEvent` |
| `AREA_ENTER` | `area.enter` | **Ninguno** (no hay seguimiento de movimiento) |

`AreaPermission::all()` devuelve la lista; `AreaPermission::isValidId($id)` valida el formato.

Todos vienen registrados en cada servicio con valor por defecto **ALLOW** ("sin área, sin restricción"), o el que pongas con `setDefaultPolicy()`.

### 7.2 Permisos propios

```php
AreaService::create($this)->registerPermission("mochilas.abrir", false)->build();
// o después: $areas->registerPermission("mochilas.abrir", false);
```

El segundo argumento es el valor cuando ningún área decide.

### 7.3 Regla de resolución (`can`, `getEffectiveValue`)

Dado un sujeto, una posición y un permiso:

1. **Bypass global** (`setBypass`) → `ALLOW`.
2. Se toman las áreas que **contienen** la posición, ordenadas por: **prioridad desc → menor volumen → orden de inserción**.
3. En cada área, el **primer estado distinto de `INHERIT`** decide, evaluando en este orden:
   1. entrada **explícita del miembro** para ese permiso;
   2. **propietario** → `ALLOW` (si `ownerBypass` está activo);
   3. **permiso general** del área.
4. Si el área da `INHERIT` y tiene **padre**, se repiten los pasos 3.1–3.3 con el padre (y el padre del padre…) **antes** de pasar al área siguiente.
5. Si ninguna decide → **valor por defecto** del permiso.

Notas:

- Una entrada explícita de miembro **gana al propietario** (un propietario puede tener un `DENY` propio).
- Si no hay áreas en el mundo o en esa posición, el resultado es el valor por defecto (o `true` si el jugador tiene bypass).
- La cadena de padres tiene una profundidad máxima de seguridad de 32; los ciclos se rechazan al asignar el padre.

### 7.4 Herencia por padre

```php
Area::builder()->setId("ciudad")->...->setPermission(AreaPermission::BLOCK_BREAK, false)->register($areas);
Area::builder()->setId("plaza")->...->setParent("ciudad")->setPriority(5)->register($areas);
```

`plaza` no define `block.break` → hereda el `DENY` de `ciudad` (aunque `ciudad` tenga menor prioridad o sea otra región). `getEffectiveValue()` reporta `ciudad` como el área que decidió.

- El padre debe existir al asignarlo (si no: `InvalidAreaException`).
- Asignar un padre que cree un ciclo lanza `InvalidAreaException`.
- Al **borrar** el padre, los hijos quedan sin padre.
- Al **cargar** datos con padre inexistente o ciclo, se corta el vínculo y se avisa por consola.

### 7.5 Condiciones por lambda

```php
$area->setPermissionCondition(AreaPermission::BLOCK_BREAK,
    fn(?Player $player, string $subjectId, Area $area, string $permission) : bool => esDeNoche());
```

- Si devuelve `false`, las reglas **explícitas** de ese permiso en esa área (entrada de miembro y permiso general) se saltan: cuentan como `INHERIT`.
- El **bypass del propietario no depende** de la condición.
- La lambda solo se evalúa si hay algo explícito que gobernar.
- `$player` es `null` si se consultó con un id (string) en vez de un `Player`.
- Una excepción dentro de la lambda se propaga a quien llamó a `can()`.
- **Las lambdas no se guardan** (no son serializables): vuelve a asignarlas tras cada carga (por ejemplo en `onReady`).

---

## 8. Listener de protección (`enableListener`)

```php
$areas->enableListener();                                    // todos los permisos con evento
$areas->enableListener([AreaPermission::BLOCK_BREAK]);       // solo algunos
```

Sin llamar a este método **la librería no registra ningún evento**.

### 8.1 Qué se comprueba

| Permiso | Sujeto | Posición comprobada | Notas |
|---|---|---|---|
| `block.break` | el jugador | el bloque | |
| `block.place` | el jugador | **cada** bloque de la transacción | Si cualquiera está denegado, se cancela todo |
| `block.interact` | el jugador | el bloque | Solo clic derecho en bloque |
| `container.open` | el jugador | el bloque | Si el bloque tiene un `Container` (cofres, etc.) |
| `entity.interact` | el jugador | posición de la entidad | |
| `attack.player` | el atacante | posición de la **víctima** | PvP |
| `attack.entity` | el atacante | posición de la víctima | A entidades que no son jugador |
| `damage.receive` | la víctima | su posición | **Toda** causa de daño (caída, vacío, fuego...). Un `DENY` lo cancela todo |
| `item.drop` | el jugador | su posición | |
| `item.pickup` | el jugador | su posición | |

### 8.2 Comportamiento y eficiencia

- Un handler por **clase de evento necesaria** (según los permisos pedidos).
- Prioridad `HIGH`; **no procesa eventos ya cancelados**.
- Cada handler sale en O(1) si el mundo no tiene áreas.
- Llamar `enableListener()` varias veces **no duplica** handlers.
- Por defecto, si `can()` da `false`, **solo cancela el evento** (no manda mensajes).

### 8.3 Sobrescribir con lambdas (`override`)

```php
$areas->enableListener()->override(AreaPermission::BLOCK_BREAK,
    function(BlockBreakEvent $e, AreaService $areas) : void{
        if(!$areas->can($e->getPlayer(), $e->getBlock()->getPosition(), AreaPermission::BLOCK_BREAK)){
            $e->cancel();
            $e->getPlayer()->sendMessage("§cZona protegida");
        }
    });
```

- `override($permiso, fn(Event, AreaService): void)` **reemplaza por completo** el manejo por defecto de ese permiso: la lambda decide si cancela, qué mensaje mostrar, etc.
- `removeOverride($permiso)` restaura el comportamiento por defecto.
- Se puede llamar antes o después de `enableListener()`.
- Para permisos que comparten evento (`block.interact`/`container.open`, `attack.player`/`attack.entity`), el handler decide cuál aplica y busca el override de **ese** permiso.

---

## 9. Modo creación (`enableCreationMode`)

Permite crear áreas **rompiendo dos bloques**, sin escribir coordenadas.

```php
$areas->enableCreationMode($player, true, Area::builder()->setId("granja")->setOwner($uuid))
    ->onPos1(fn(Player $p, Location $pos1) => $p->sendMessage("Pos1 elegida"))
    ->onCreate(function(Player $p, AreaBuilder $b, Location $pos1, Location $pos2) : void{
        $b->setName("Granja")->register($this->areas);
    });
```

### 9.1 Firma

`enableCreationMode(Player $player, bool $fullHeight = false, ?AreaBuilder $data = null) : CreationMode`

- `$data`: builder con los datos del área (id, nombre, prioridad, dueño, permisos, `setDenyOverlap`…) **sin límites**. Se **clona** al terminar, así que puedes reutilizarlo.
- `$fullHeight = true`: las Y se fijan al **mínimo y máximo reales del mundo** (`World::getMinY()` y `World::getMaxY() - 1`), ignorando la Y de los bloques elegidos.

### 9.2 Flujo

1. El **siguiente bloque que el jugador rompa es pos1** (se ejecuta `onPos1`).
2. El **siguiente es pos2**: se crea el área o se ejecuta `onCreate`.
3. La sesión termina (es de **un solo uso**).

El evento de romper bloque se **cancela** (el bloque no se destruye) a prioridad `LOWEST`, antes que cualquier protección.

### 9.3 Métodos de `CreationMode`

| Método | Descripción |
|---|---|
| `onPos1(?Closure)` | `fn(Player, Location $pos1): void` — al elegir pos1 (y de nuevo si pos2 cae en otro mundo y se toma como nueva pos1) |
| `onCreate(?Closure)` | `fn(Player, AreaBuilder, Location $pos1, Location $pos2): void` — **sobrescribe** lo que pasa al elegir pos2. El builder recibido ya trae los límites |
| `onSuccess(?Closure)` | `fn(Area): void` — solo en la creación **por defecto** (sin `onCreate`) |
| `onFail(?Closure)` | `fn(AreaException, ?Area): void` — solo en la creación por defecto. Sin esta lambda se avisa en consola |
| `getPlayer()`, `getPos1()`, `isFullHeight()`, `isActive()` | Lectura |
| `cancel()` | Cancela la sesión |

### 9.4 Servicio

| Método | Descripción |
|---|---|
| `enableCreationMode(...)` | Inicia la sesión del jugador (reemplaza una anterior suya) |
| `disableCreationMode(Player)` | Cancela la sesión |
| `getCreationMode(Player)` | La sesión activa o `null` |

### 9.5 Reglas

- **Sin `onCreate`**: el área se registra por defecto con el builder de datos (respetando su `setDenyOverlap`). Si faltan datos (p. ej. el id) no se crea y se avisa (`onFail` o consola).
- **Con `onCreate`**: la librería no registra nada; tú decides (puedes validar, pedir confirmación, modificar el builder...). Una excepción en tu lambda se propaga al manejador del evento (PocketMine la registra en consola).
- Si pos2 cae en **otro mundo** que pos1, ese golpe se toma como **nueva pos1**.
- La sesión se limpia sola cuando el jugador sale del servidor.
- La librería **no envía mensajes**: usa `onPos1`, `onSuccess`, `onFail` u `onCreate`.

---

## 10. Reclamos: `denyOverlap` y `setSquare`

Pensado para facciones, parcelas y reclamos de terreno.

### 10.1 Rechazar solapes (`denyOverlap`)

```php
Area::builder()->setId("claim_rojos")->setOwner($uuid)
    ->setSquare($player->getLocation(), 8)
    ->setDenyOverlap(true)                                   // opcional, por defecto false
    ->register($this->areas,
        onSuccess: fn(Area $a) => $player->sendMessage("§aReclamo creado"),
        onFail: function(AreaException $e, ?Area $a) use ($player) : void{
            $player->sendMessage($e instanceof AreaOverlapException
                ? "§cNo se pudo: está dentro de otra área (" . $e->getConflicts()[0]->getId() . ")"
                : "§cNo se pudo: " . $e->getMessage());
        });
```

Equivalente directo: `$areas->addArea($area, denyOverlap: true, onSuccess: ..., onFail: ...)`.

**Qué cuenta como "dentro de otra área"** (se compara también la altura):

| Caso | ¿Se rechaza? |
|---|---|
| Totalmente dentro de otra | Sí |
| Rodea a otra | Sí |
| Solape parcial | Sí |
| Comparte un solo bloque (esquina/borde) | Sí |
| Adyacente sin tocar (p. ej. `x=20` y `x=21`) | **No** |
| Misma columna X/Z pero alturas distintas sin cruzarse | **No** |
| Otro mundo | **No** |
| Existe un área `worldWide` | **No** cuenta como conflicto (se ignoran las de mundo completo: son "fondo") |

**Garantías:**

- La comprobación es en **memoria** y ocurre **antes** de marcar el área para guardar: lo rechazado **nunca llega al YAML ni a la base de datos**.
- Si el servicio **aún está cargando** (base de datos asíncrona), no puede comprobar solapes y rechaza la creación con `denyOverlap` ("el servicio aún está cargando"). Sin `denyOverlap` sí deja crear.
- En `addAreas` también se validan los solapes **entre** las áreas del mismo lote; el lote es atómico.

### 10.2 Área cuadrada por radio (`setSquare`)

```php
Area::builder()->setId("claim")->setSquare($location, 10);                     // lado 21, todo el alto
Area::builder()->setId("cubo")->setSquare($location, 10, verticalRadius: 5);   // cubo
```

- Radio N → de `x-N` a `x+N` y de `z-N` a `z+N`: **2N+1 bloques de lado** (el bloque central incluido). Se usa `floor` de las coordenadas del `Location`.
- N = 0 → una sola columna.
- `verticalRadius = null` (defecto) → **todo el alto** (equivale a `setIgnoreY(true)`). Con un entero M → cubo de `y-M` a `y+M`.
- Toma el **mundo del Location** y reemplaza cualquier pos1/pos2/límites definidos antes.
- Radio negativo → `InvalidArgumentException`. `null` en `$center` o `$radius` → no hace nada.

---

## 11. Callbacks `onSuccess` / `onFail` y hooks

### 11.1 Callbacks por operación

| Operación | `$onSuccess` recibe | `$onFail` recibe |
|---|---|---|
| `AreaBuilder::register($svc, $onSuccess, $onFail)` → `?Area` | `Area` | `AreaException, ?Area` |
| `AreaService::addArea($area, $deny, $onSuccess, $onFail)` → `bool` | `Area` | `AreaException, Area` |
| `AreaService::addAreas($areas, $deny, $onSuccess, $onFail)` → `bool` | `list<Area>` | `AreaException, ?Area culpable` |
| `AreaService::removeArea($area, $onSuccess, $onFail)` → `bool` | `Area` borrada | `AreaException, ?Area` (no existe) |
| `AreaService::saveAsync($onSuccess, $onFail)` | — (todo lo pendiente quedó **escrito**) | `Throwable` |
| `AreaService::reload($onSuccess, $onFail)` | `AreaService` | `Throwable` |
| Builder del servicio: `onReady` / `onLoadFail` | `AreaService` | `Throwable` |
| `CreationMode::onSuccess` / `onFail` | `Area` | `AreaException, ?Area` |
| `CreationMode::onPos1` | `Player, Location` | — |

**Semántica común:**

- **Sin `$onFail`**: un fallo **lanza** la excepción.
- **Con `$onFail`**: no se lanza; se llama la lambda y la operación devuelve `false` (o `null` en `register`).
- Las excepciones lanzadas **dentro** de las lambdas `onSuccess`/`onFail` se **capturan y se loguean**: una lambda defectuosa no rompe la librería.
- Las operaciones en memoria (crear, borrar) son **síncronas**: sus callbacks corren en el acto.
- Lo **asíncrono** es la persistencia con base de datos, la carga inicial y `reload()`: para saber cuándo terminó la escritura usa `saveAsync($onSuccess, $onFail)`.

### 11.2 Hooks globales del servicio

Se pueden definir en el builder del servicio o después en el servicio:

| Hook | Firma | Cuándo |
|---|---|---|
| `onAreaCreate` | `fn(Area): void` | Después de crear un área (no al cargar desde disco) |
| `onAreaRemove` | `fn(Area): void` | Después de borrar |
| `onAreaUpdate` | `fn(Area, string $campo): void` | Después de modificar. Campos: `name`, `world`, `bounds`, `priority`, `owner`, `members`, `permissions`, `properties`, `parent` |
| `onReady` | `fn(AreaService): void` | Al terminar la carga inicial |
| `onLoadFail` | `fn(Throwable): void` | Si la carga inicial (o un `reload` sin su propio `onFail`) falla |

Los hooks se ejecutan **después** del cambio y **no cancelan** nada. Una excepción en un hook se captura y se loguea.

---

## 12. Almacenamiento y persistencia

Las áreas **viven siempre en memoria**. El almacenamiento solo **carga al iniciar** y **persiste los cambios**.

### 12.1 Estrategia de guardado

- Cada cambio marca el área como "sucia". Una **sola tarea** por servicio (cada 20 ticks) guarda cuando pasó `setSaveDebounce()` sin cambios (5 s YAML / 2 s DB). Si hay cambios continuos, guarda igual al pasar 6× ese tiempo.
- Si no hay cambios, **no se guarda nada**.
- Si un guardado falla, se avisa por consola y los cambios **se reintentan** en el siguiente ciclo.
- Si se borra un área y se vuelve a crear con el mismo id antes de guardar, se guarda como **actualización** (nunca se pierde).

### 12.2 Métodos de guardado

| Método | Comportamiento |
|---|---|
| `saveAsync($onSuccess, $onFail)` | Envía **todo** lo pendiente sin esperar (con DB termina más tarde; las lambdas avisan) |
| `save()` | Guarda todo lo pendiente y **espera** (bloquea con DB). Para uso manual |
| `flush()` | Igual que `save()`; es lo que se ejecuta al desactivar el plugin |
| `reload($onSuccess, $onFail)` | Guarda lo pendiente, vacía la memoria y recarga |

### 12.3 Carga fallida: protección de datos

Si la carga falla (YAML corrupto, tabla inaccesible), el servicio arranca **vacío** y **desactiva el guardado** hasta que un `reload()` funcione, para no sobrescribir datos que no pudo leer. Un **área inválida** (campo mal escrito, permiso no registrado…) se **omite con una advertencia** y no tumba a las demás.

### 12.4 `YamlStorage` (por defecto)

- Archivo `areas.yml` en el `plugin_data` **del plugin dueño** (ruta configurable: `new YamlStorage($ruta)` o `YamlStorage::inFolder($carpeta, $nombre)`).
- **Reescribe el archivo completo** en cada guardado, de forma **atómica** (archivo temporal + `rename`), en el hilo principal.
- Ideal para cientos de áreas. Con decenas de miles, usa base de datos (ver sección 14).

**Formato del archivo:**

```yaml
version: 1
areas:
  spawn:                       # el id es la clave
    world: mundo
    name: Spawn                # opcional
    min: [-50, 0, -50]
    max: [50, 255, 50]
    ignoreY: false             # opcional (solo si true)
    worldWide: false           # opcional (si true se omiten min/max)
    priority: 10
    owner: 7b2c...-uuid        # opcional
    parent: ciudad             # opcional
    members:
      uuid-del-miembro:
        block.break: true
        block.place: false
    permissions:
      block.break: false
    properties:
      faccion: rojos
    createdAt: 1700000000
```

Reglas: `min`/`max` son `[x, y, z]` de enteros; los permisos son booleanos; `priority` es entero; las propiedades siguen las reglas de la sección 5.4.

### 12.5 `DatabaseStorage` (SQLite o MySQL con libasynql)

```php
// libasynql::create exige al menos un archivo .sql en los resources de TU plugin.
// Para JisanAreas basta uno mínimo por dialecto:
//   resources/sqlite.sql  ->  contiene solo la línea:  -- #! sqlite
//   resources/mysql.sql   ->  contiene solo la línea:  -- #! mysql
$connector = libasynql::create($this, $this->getConfig()->get("database"),
    ["sqlite" => "sqlite.sql", "mysql" => "mysql.sql"]);

$dialect = strtolower((string) $this->getConfig()->getNested("database.type")) === "mysql"
    ? DatabaseStorage::MYSQL : DatabaseStorage::SQLITE;

$this->areas = AreaService::create($this)
    ->setStorage(DatabaseStorage::create($connector, $dialect, "mi_plugin_"))   // prefijo opcional
    ->build();
```

- **Tu plugin** crea y cierra el `DataConnector` (ciérralo en `onDisable`, después de que JisanAreas haya guardado).
- JisanAreas carga sus **propios queries** (embebidos en código) sobre ese conector; no dependen de archivos del virion.
- El **prefijo de tablas** acepta `[A-Za-z0-9_]*`. Si no lo das, se deriva del nombre del plugin (en minúsculas, con `_`).
- Un mismo `DataConnector` admite **una** `DatabaseStorage` por prefijo (libasynql rechaza statements duplicados).
- **Nombres de statements**: `jisanareas.<prefijo>.<nombre>` (`init_areas`, `init_members`, `select_areas`, `select_members`, `upsert_area`, `delete_area`, `delete_members`, `insert_member`).

**Esquema** (compatible con SQLite y MySQL):

Tabla `{prefijo}areas`:

| Columna | Tipo | Notas |
|---|---|---|
| `id` | `VARCHAR(190)` PK | |
| `name` | `TEXT` | `''` = sin nombre |
| `world` | `VARCHAR(190)` | |
| `min_x`, `min_y`, `min_z`, `max_x`, `max_y`, `max_z` | `BIGINT` | `BIGINT` porque `ignoreY` usa `PHP_INT_MIN/MAX` |
| `ignore_y`, `world_wide` | `INT` | 0/1 |
| `priority` | `INT` | |
| `owner` | `VARCHAR(64)` | `''` = sin dueño |
| `parent` | `VARCHAR(190)` | `''` = sin padre |
| `permissions` | `TEXT` | JSON `{permiso: bool}` |
| `properties` | `TEXT` | JSON |
| `created_at`, `updated_at` | `BIGINT` | |

Tabla `{prefijo}area_members`: `area_id VARCHAR(190)`, `player_id VARCHAR(64)`, `permissions TEXT` (JSON), clave primaria `(area_id, player_id)`.

**Cómo escribe:**

- Solo se escriben las áreas **modificadas** y los ids borrados, en **lotes** de `setBatchSize()` operaciones (50).
- Los lotes se **serializan** (uno activo a la vez) y, dentro de un lote, van **por fases**: primero upsert de áreas y borrado de miembros, luego inserción de miembros. Así el orden es correcto aunque MySQL use varios workers.
- Lo que se serializa a datos se calcula **al encolar**, así que cambios posteriores no contaminan un lote en vuelo.
- Al desactivar el plugin se espera (una vez) a que terminen las escrituras pendientes.
- Mientras la carga asíncrona está en curso, **lo hecho en memoria manda** sobre lo cargado.

### 12.6 Almacenamiento propio

Puedes implementar `AreaStorage` (métodos `bind`, `load`, `save`, `flush`, `isAsync`) y pasarlo a `setStorage()`.

---

## 13. Ciclo de vida

```
onEnable():
  AreaService::create($this)->...->build()
      ├─ registra limpieza automática (PluginDisableEvent)
      ├─ programa la tarea de guardado (cada 20 ticks)
      └─ carga las áreas
           ├─ YAML: de inmediato (isReady() == true al volver de build())
           └─ DB: asíncrona (onReady avisa)
  [uso normal: can(), addArea(), listeners...]

PluginDisableEvent (de tu plugin):
  1. guarda todo lo pendiente (espera una vez)
  2. libera áreas, índice, sesiones de creación y hooks
  3. (el DataConnector lo cierras tú en onDisable)
```

- `PluginDisableEvent` se dispara **antes** de `onDisable()`, así que el guardado final ocurre con el conector todavía abierto.
- Tras `shutdown()` el servicio queda vacío; no lo uses más.
- Si usas `Area` fuera del servicio (sin registrar), no hay guardado ni reindexado.
- Todo se debe usar desde el **hilo principal**.

---

## 14. Rendimiento

### 14.1 Diseño del índice

- Índice por **mundo** y por **chunk** (clave entera `(cx << 32) | cz`, sin strings).
- Áreas "grandes" (más de 256 chunks por defecto) y de **mundo completo** van a una lista aparte por mundo.
- **Caché** acotada (4096 chunks, expulsión FIFO) de candidatas ya fusionadas y ordenadas, que se invalida cuando cambia cualquier área que afecte a ese chunk.
- Consulta: **O(1)** promedio por hash + **O(k)**, con *k* = áreas candidatas de ese chunk.
- Reindexar un área solo toca **esa** área (O(chunks que ocupa)).
- Cargas masivas: `addAreas()` (una sola invalidación de cachés).

### 14.2 Medidas (benchmark: `php bench/benchmark.php`)

PHP 8.3 CLI, sin servidor ni JIT; incluyen el costo del bucle de medición; varían ±30 % entre corridas.

| Áreas | `can()` en parcela | `can()` en hueco | chunk sin áreas | otro mundo | carga en lote |
|---|---|---|---|---|---|
| 100 | ~0.8 µs | ~0.25 µs | ~0.19 µs | ~0.09 µs | 0.3 ms |
| 1 000 | ~0.9 µs | ~0.4 µs | ~0.19 µs | ~0.09 µs | 4 ms |
| 10 000 | ~1.0 µs | ~0.6 µs | ~0.19 µs | ~0.09 µs | 63 ms |
| 100 000 | ~1.6 µs | ~1.5 µs | ~0.18 µs | ~0.09 µs | 1.8 s (≈240 MB) |

Reindexar un área: ~0.04 ms.

### 14.3 Impacto en TPS

Un tick dura 50 ms; una consulta cuesta microsegundos, de modo que las consultas **no** afectan a los TPS en la práctica (mil comprobaciones en un tick serían ~1–2 ms). No hay eventos de movimiento ni tareas por área.

**El único punto a vigilar es `YamlStorage`**, que reescribe el archivo completo en el hilo principal:

| Áreas | Guardar YAML | Cargar |
|---|---|---|
| 100 | 2 ms | 2 ms |
| 1 000 | 17 ms | 24 ms |
| 10 000 | 135 ms | 193 ms |
| 50 000 | 584 ms | 911 ms |

Recomendación: con **miles de áreas o más** (facciones, parcelas), usa **`DatabaseStorage`**.

> Estas cifras son de la librería sola, fuera de PocketMine. La verificación definitiva es medir tu servidor con `/timings`.

---

## 15. Excepciones

```
RuntimeException
└─ AreaException                       (base de la librería)
   ├─ InvalidAreaException             área inválida: falta id/mundo/límites, padre inexistente o con ciclo, ya pertenece a un servicio, servicio cargando, etc.
   ├─ DuplicateAreaException           ya existe un área con ese id
   ├─ AreaOverlapException             se solapa con otra (getAreaId(), getConflicts())
   ├─ UnknownPermissionException       permiso no registrado o con formato inválido
   ├─ InvalidPropertyException         propiedad no serializable
   └─ StorageException                 error de almacenamiento
```

Además se usa `InvalidArgumentException` (de PHP) para valores presentes pero inválidos: prioridad no numérica, radio negativo, `pos1`/`pos2` en mundos distintos, tamaño de lote < 1, etc.

Los mensajes incluyen el **id del área** y el **campo** inválido.

---

## 16. Recetas

### 16.1 Reclamos de facciones

```php
// Reclamar un cuadrado de radio 15 alrededor del jugador, sin permitir solapes
Area::builder()
    ->setId("claim_" . $faction)
    ->setOwner($leaderUuid)
    ->setSquare($player->getLocation(), 15)
    ->setDenyOverlap(true)
    ->setPriority(5)
    ->setProperty("faction", $faction)
    ->setPermission(AreaPermission::BLOCK_BREAK, false)     // los extraños no rompen
    ->setPermission(AreaPermission::BLOCK_PLACE, false)
    ->register($areas,
        fn(Area $a) => $player->sendMessage("Reclamo creado"),
        fn(AreaException $e) => $player->sendMessage($e instanceof AreaOverlapException
            ? "Ya hay un reclamo aquí" : $e->getMessage()));

// Todos los reclamos de una facción (indexado, O(1))
$claims = $areas->getAreasByProperty("faction", $faction);

// Añadir un miembro de la facción con permiso de construir
$area->addMember($memberUuid, [
    AreaPermission::BLOCK_BREAK => true,
    AreaPermission::BLOCK_PLACE => true,
    AreaPermission::CONTAINER_OPEN => true,
]);
```

### 16.2 Spawn protegido con bypass de admins

```php
$areas = AreaService::create($this)
    ->setBypass(fn(Player $p) => $p->hasPermission("spawn.admin"))
    ->build();
$areas->enableListener();

Area::builder()->setId("spawn")->setPositions($a, $b)->setPriority(100)
    ->setPermission(AreaPermission::BLOCK_BREAK, false)
    ->setPermission(AreaPermission::BLOCK_PLACE, false)
    ->setPermission(AreaPermission::ATTACK_PLAYER, false)       // sin PvP
    ->setPermission(AreaPermission::DAMAGE_RECEIVE, false)      // invulnerables
    ->register($areas);
```

### 16.3 Mundo protegido, con zonas donde sí se construye

```php
$areas = AreaService::create($this)->setDefaultPolicy(true)->build();

Area::builder()->setId("mundo_base")->setWorld("lobby")->setWorldWide(true)->setPriority(-100)
    ->setPermission(AreaPermission::BLOCK_BREAK, false)
    ->setPermission(AreaPermission::BLOCK_PLACE, false)
    ->register($areas);

Area::builder()->setId("zona_build")->setPositions($a, $b)->setPriority(0)
    ->setPermission(AreaPermission::BLOCK_BREAK, true)
    ->setPermission(AreaPermission::BLOCK_PLACE, true)
    ->register($areas);
```

### 16.4 Zona sin permisos por defecto (política DENY)

```php
$areas = AreaService::create($this)->setDefaultPolicy(false)->build();   // todo denegado salvo lo que un área permita
```

### 16.5 Permiso propio y consulta manual

```php
$areas = AreaService::create($this)->registerPermission("mochilas.abrir", false)->build();
// ...
if($areas->can($player, $player->getPosition(), "mochilas.abrir")){ /* abrir */ }
```

### 16.6 Permiso condicionado (solo de noche)

```php
$area->setPermissionCondition(AreaPermission::BLOCK_BREAK,
    fn(?Player $p, string $id, Area $a, string $perm) : bool => $p?->getWorld()->getTime() > 13000);
```

Recuerda: las condiciones no se guardan; vuelve a asignarlas tras cada carga (en `onReady`).

### 16.7 Herencia: subárea que hereda de una zona padre

```php
Area::builder()->setId("ciudad")->setPositions($a, $b)->setPermission(AreaPermission::BLOCK_BREAK, false)->register($areas);
Area::builder()->setId("plaza")->setPositions($c, $d)->setParent("ciudad")->setPriority(5)->register($areas);
// "plaza" no define block.break: hereda el DENY de "ciudad"
```

### 16.8 Importación masiva atómica

```php
$areas->addAreas($listaDeAreas, true,
    onSuccess: fn(array $added) => $this->getLogger()->info(count($added) . " áreas importadas"),
    onFail: fn(AreaException $e, ?Area $culpable) => $this->getLogger()->error($e->getMessage()));
```

### 16.9 Saber cuándo quedó guardado en la base de datos

```php
$areas->saveAsync(
    onSuccess: fn() => $player->sendMessage("Guardado"),
    onFail: fn(Throwable $e) => $this->getLogger()->error($e->getMessage()));
```

### 16.10 Mostrar mensaje personalizado al bloquear una acción

```php
$areas->enableListener()->override(AreaPermission::BLOCK_PLACE,
    function(BlockPlaceEvent $e, AreaService $areas) : void{
        $world = $e->getBlockAgainst()->getPosition()->getWorld()->getFolderName();
        foreach($e->getTransaction()->getBlocks() as [$x, $y, $z, $_]){
            if(!$areas->canXYZ($e->getPlayer(), $world, $x, $y, $z, AreaPermission::BLOCK_PLACE)){
                $e->cancel();
                $e->getPlayer()->sendMessage("§cNo puedes construir aquí");
                return;
            }
        }
    });
```

### 16.11 Saber en qué área está un jugador

```php
$area = $areas->getAreaAt($player);                 // la de mayor prioridad
$todas = $areas->getAreasAt($player);               // todas, ordenadas
$decide = $areas->getEffectiveValue($player, $player->getPosition(), AreaPermission::BLOCK_BREAK);
// $decide->area?->getId() dice qué área decidió
```

---

## 17. Preguntas frecuentes y solución de problemas

**`can()` devuelve `true` pero esperaba `false`.**
Comprueba con `getEffectiveValue()` qué área decidió (`->area`). Causas típicas: el jugador es propietario del área (bypass del dueño), tiene bypass global, hay un área de mayor prioridad que permite, la condición de una lambda devolvió `false` (la regla se saltó), o el permiso no está definido y se usó el valor por defecto.

**`UnknownPermissionException` al crear un área o al llamar a `can()`.**
El permiso no está registrado. Usa `registerPermission()` **antes de `build()`** (en el builder) para que también valide las áreas cargadas.

**Un área guardada no aparece tras reiniciar.**
Revisa la consola: un área con un campo inválido o con un permiso no registrado se omite con una advertencia. Con YAML, comprueba que el archivo sea válido.

**"el guardado queda desactivado".**
La carga falló (YAML corrupto, tabla inaccesible). Arregla el origen y llama a `reload()`; mientras tanto no se sobrescribe nada.

**Las condiciones (lambdas) desaparecieron tras reiniciar.**
Es lo esperado: no se persisten. Vuelve a asignarlas en `onReady`.

**`denyOverlap` rechaza mi reclamo de forma inesperada.**
Comprueba la excepción: `AreaOverlapException::getConflicts()` lista las áreas en conflicto. Recuerda que compartir **un solo bloque** cuenta como solape y que se compara también la altura; un reclamo `setSquare` sin `verticalRadius` cubre **todo el alto**.

**`denyOverlap` falla con "cargando".**
Estás usando una base de datos asíncrona y el servicio aún no terminó de cargar. Espera a `onReady` antes de aceptar reclamos.

**El jugador rompe bloques en un área protegida.**
¿Llamaste a `enableListener()`? Sin él no hay protección automática. También: otro plugin puede cancelar/permitir antes, y el listener ignora eventos ya cancelados.

**`damage.receive` = DENY y los jugadores no mueren por caída/vacío.**
Es así: `damage.receive` cancela **toda** causa de daño a jugadores en esa área. Usa `override()` si quieres excepciones.

**Mi plugin crea dos veces el servicio.**
Cada llamada a `build()` crea uno nuevo con su propio listener/tareas. Crea **uno** por plugin y guárdalo en una propiedad.

**Quiero detectar cuando un jugador entra o sale de un área.**
No está incluido (no hay seguimiento de movimiento). Puedes hacerlo tú con `PlayerMoveEvent` (o una tarea) y `getAreaAt($player)` comparando con el área anterior; `getAreaAt` es muy barata.

---

## 18. Limitaciones conocidas

- **Sin eventos de entrada/salida** de áreas ni seguimiento de movimiento. `area.enter` existe como permiso para tu lógica, pero no tiene evento asociado.
- **Las lambdas (condiciones) no se persisten.**
- **`YamlStorage` reescribe el archivo completo** en el hilo principal: con decenas de miles de áreas puede causar tirones; usa `DatabaseStorage`.
- **`DatabaseStorage`**: una instancia por prefijo en cada `DataConnector`; requiere libasynql; se probó con SQLite (parser y formateo reales de libasynql), **no con MySQL**.
- Las áreas de **mundo completo** se ignoran en la comprobación de solapes.
- Una búsqueda por dueño, miembro o mundo es **O(n)**; solo la búsqueda por propiedad está indexada.
- El **mundo** de un área se identifica por el **nombre de su carpeta**; si renombras/mueves mundos, actualiza las áreas con `setWorld()`.
- Todo debe usarse desde el **hilo principal**.
- La librería **no envía mensajes** ni define comandos.
- Verificada con la suite de tests y un servidor simulado; **no se ha probado en un servidor PocketMine real** (la prueba definitiva es tu servidor).

---

## 19. Pruebas

La suite incluye 95 tests (índice espacial, resolución de permisos, serialización, YAML, base de datos, servicio completo, modo creación, reclamos y callbacks).

```bash
php tests/run.php                 # sin dependencias: mini-sustituto de PHPUnit + stubs mínimos de PocketMine
php tests/run.php Claim           # solo los tests cuya clase contenga "Claim"

# con PHPUnit real:
composer install && vendor/bin/phpunit          # ver phpunit.xml

# tests de DatabaseStorage (parser real de libasynql sobre SQLite):
LIBASYNQL_SRC=/ruta/a/libasynql/src php tests/run.php Database
```

Benchmark: `php bench/benchmark.php`.

Plugin de ejemplo: carpeta `example/` (`plugin.yml` y `src/example/Main.php`) con parcelas, reclamos por radio, miembros y modo creación.

---

## 20. Apéndices

### A. Firmas de todas las lambdas

| Lambda | Firma |
|---|---|
| `setBypass` | `fn(Player $player): bool` |
| `setPlayerIdResolver` | `fn(Player $player): string` |
| `setPermissionCondition` | `fn(?Player $player, string $subjectId, Area $area, string $permission): bool` |
| `addArea / register` · `onSuccess` | `fn(Area $area): void` |
| `addArea / register` · `onFail` | `fn(AreaException $motivo, ?Area $area): void` |
| `addAreas` · `onSuccess` | `fn(list<Area> $agregadas): void` |
| `addAreas` · `onFail` | `fn(AreaException $motivo, ?Area $culpable): void` |
| `removeArea` · `onSuccess` | `fn(Area $borrada): void` |
| `removeArea` · `onFail` | `fn(AreaException $motivo, ?Area $area): void` |
| `saveAsync` · `onSuccess` | `fn(): void` |
| `saveAsync` · `onFail` | `fn(Throwable $e): void` |
| `reload` · `onSuccess` / `onReady` | `fn(AreaService $servicio): void` |
| `reload` · `onFail` / `onLoadFail` | `fn(Throwable $e): void` |
| `onAreaCreate` / `onAreaRemove` | `fn(Area $area): void` |
| `onAreaUpdate` | `fn(Area $area, string $campo): void` |
| `ProtectionListener::override` | `fn(Event $evento, AreaService $servicio): void` |
| `CreationMode::onPos1` | `fn(Player $player, Location $pos1): void` |
| `CreationMode::onCreate` | `fn(Player $player, AreaBuilder $builder, Location $pos1, Location $pos2): void` |
| `CreationMode::onSuccess` | `fn(Area $area): void` |
| `CreationMode::onFail` | `fn(AreaException $motivo, ?Area $area): void` |

### B. Valores por defecto

| Opción | Valor |
|---|---|
| Política por defecto de permisos | ALLOW |
| Bypass del propietario | activado |
| Umbral de "área grande" | 256 chunks |
| Límite de caché | 4096 chunks |
| Espera de guardado | 5 s (YAML), 2 s (DB) |
| Tamaño de lote en DB | 50 operaciones |
| Intervalo de la tarea de guardado | 20 ticks |
| Fallar si el mundo no existe | no (solo advierte) |
| Archivo YAML | `areas.yml` en el `plugin_data` del plugin dueño |
| Prioridad de un área | 0 |
| `denyOverlap` | false |
| Prioridad de los handlers del listener de protección | `HIGH` |
| Prioridad del listener del modo creación | `LOWEST` |
| Alto asumido para el volumen de un área `ignoreY` | 1024 |

### C. Estructura del proyecto

```
JisanAreas/
├─ composer.json, virion.yml, phpunit.xml, README.md
├─ src/rubenjisan/JisanAreas/
│  ├─ Area.php, AreaBuilder.php, AreaService.php, AreaServiceBuilder.php
│  ├─ AreaPermission.php, PermissionState.php, Resolution.php
│  ├─ CreationMode.php, AreaChangeListener.php (interno)
│  ├─ Index/        SpatialIndex.php, PermissionResolver.php
│  ├─ Protection/   ProtectionListener.php
│  ├─ Storage/      AreaStorage.php, YamlStorage.php, DatabaseStorage.php, AreaSerializer.php
│  └─ Exception/    AreaException, InvalidArea, DuplicateArea, AreaOverlap, UnknownPermission, InvalidProperty, Storage
├─ tests/           run.php, bootstrap.php, shim/, stubs/, Unit/
├─ bench/           benchmark.php
└─ example/         plugin.yml, src/example/Main.php
```

### D. Reglas de orden y desempate (resumen)

1. Mayor **prioridad** primero.
2. Si empatan, menor **volumen** (el área más específica).
3. Si empatan, el área **registrada antes**.

### E. Glosario

| Término | Significado |
|---|---|
| Área | Región 3D con permisos, miembros y propiedades |
| Servicio | `AreaService`: gestiona las áreas de **un** plugin |
| Sujeto | Quien consulta un permiso: un `Player` o su id (string) |
| Candidatas | Áreas indexadas para el chunk de un punto (antes de la prueba exacta de contención) |
| Área grande | Área con más chunks que el umbral: se mantiene en una lista aparte |
| Bypass | Anulación global (admin) que permite todo |
| Sucia | Área modificada que aún no se ha guardado |
| Resolución | Proceso que decide ALLOW/DENY de un permiso en una posición |
