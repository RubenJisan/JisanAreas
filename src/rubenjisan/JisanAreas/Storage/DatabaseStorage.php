<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Storage;

use Closure;
use InvalidArgumentException;
use poggit\libasynql\DataConnector;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\StorageException;
use SplQueue;
use Throwable;
use function array_shift;
use function count;
use function fopen;
use function fwrite;
use function in_array;
use function json_encode;
use function preg_match;
use function preg_replace;
use function rewind;
use function strtolower;
use function time;
use const JSON_THROW_ON_ERROR;

/**
 * Almacenamiento con libasynql (SQLite o MySQL). REQUIERE libasynql en el plugin dueño; esta es la única clase de la
 * librería que lo referencia, así que con YamlStorage no hace falta tenerlo.
 *
 * - El plugin dueño crea el DataConnector (la librería NO crea la conexión) y lo pasa aquí junto con su dialecto.
 * - Los statements se generan por código (el prefijo de tablas se inyecta en el SQL, porque libasynql solo permite
 *   variables en valores) y se cargan con loadQueryFile() sobre un stream en memoria: no dependen de recursos del virion.
 * - Todas las operaciones son asíncronas. Los lotes se serializan (uno activo a la vez) y, dentro de un lote, las
 *   operaciones van por fases (primero áreas y borrado de miembros, luego inserción de miembros) para que el orden sea
 *   correcto aunque MySQL use varios workers.
 * - Esquema: {prefijo}areas y {prefijo}area_members; permisos y propiedades en JSON (TEXT).
 *
 * Restricción: un mismo DataConnector solo admite UNA DatabaseStorage por prefijo (libasynql rechaza statements duplicados).
 */
final class DatabaseStorage implements AreaStorage{

	public const SQLITE = "sqlite";
	public const MYSQL = "mysql";

	private ?string $prefix;
	private bool $bound = false;
	private string $q = "";
	private string $tAreas = "";
	private string $tMembers = "";

	/** @var SplQueue<array{list<list<array{string, array<string, mixed>}>>, ?Closure, ?Closure}> */
	private SplQueue $batches;
	private bool $running = false;

	/**
	 * @param string      $dialect     "sqlite" o "mysql" (el mismo con el que creaste el DataConnector)
	 * @param string|null $tablePrefix prefijo de tablas ([A-Za-z0-9_]*). null = derivado del nombre del plugin dueño.
	 */
	public function __construct(private DataConnector $connector, private string $dialect, ?string $tablePrefix = null){
		if(!in_array($dialect, [self::SQLITE, self::MYSQL], true)){
			throw new InvalidArgumentException("Dialecto no soportado '$dialect' (usa 'sqlite' o 'mysql')");
		}
		if($tablePrefix !== null && preg_match('/^[A-Za-z0-9_]*$/', $tablePrefix) !== 1){
			throw new InvalidArgumentException("Prefijo de tablas inválido '$tablePrefix' (solo letras, dígitos y _)");
		}
		$this->prefix = $tablePrefix;
		$this->batches = new SplQueue();
	}

	public static function create(DataConnector $connector, string $dialect, ?string $tablePrefix = null) : self{
		return new self($connector, $dialect, $tablePrefix);
	}

	public function getTablePrefix() : ?string{ return $this->prefix; }

	public function bind(string $pluginName) : void{
		if($this->bound){
			return;
		}
		if($this->prefix === null){
			$this->prefix = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', "_", $pluginName)) . "_";
		}
		$this->tAreas = $this->prefix . "areas";
		$this->tMembers = $this->prefix . "area_members";
		$this->q = "jisanareas." . ($this->prefix === "" ? "default" : $this->prefix) . ".";

		$fh = fopen("php://memory", "w+b");
		if($fh === false){
			throw new StorageException("No se pudo crear el stream en memoria para los queries");
		}
		fwrite($fh, $this->buildSql());
		rewind($fh);
		$this->connector->loadQueryFile($fh, "jisanareas(" . $this->prefix . ")");
		$this->bound = true;
	}

	public function isAsync() : bool{
		return true;
	}

	public function load(Closure $onLoaded, Closure $onError, Closure $onWarning) : void{
		$q = $this->q;
		$this->connector->executeGeneric($q . "init_areas", [], function() use ($q, $onLoaded, $onError, $onWarning) : void{
			$this->connector->executeGeneric($q . "init_members", [], function() use ($q, $onLoaded, $onError, $onWarning) : void{
				$this->connector->executeSelect($q . "select_areas", [], function(array $areaRows) use ($q, $onLoaded, $onError, $onWarning) : void{
					$this->connector->executeSelect($q . "select_members", [], function(array $memberRows) use ($areaRows, $onLoaded, $onWarning) : void{
						/** @var array<string, array<string, array<string, bool>>> $members */
						$members = [];
						foreach($memberRows as $row){
							try{
								$perms = \json_decode((string) $row["permissions"], true, 512, JSON_THROW_ON_ERROR);
								$members[(string) $row["area_id"]][(string) $row["player_id"]] = \is_array($perms) ? $perms : [];
							}catch(Throwable $e){
								$onWarning("Miembro '{$row["player_id"]}' del área '{$row["area_id"]}' ignorado: " . $e->getMessage());
							}
						}
						$areas = [];
						foreach($areaRows as $row){
							try{
								$areas[] = AreaSerializer::fromRow($row, $members[(string) $row["id"]] ?? []);
							}catch(AreaException $e){
								$onWarning($e->getMessage());
							}
						}
						$onLoaded($areas);
					}, $onError);
				}, $onError);
			}, $onError);
		}, $onError);
	}

	public function save(array $dirty, array $removedIds, array $all, ?Closure $onSuccess = null, ?Closure $onError = null) : void{
		$q = $this->q;
		$now = time();
		$phase0 = [];
		$phase1 = [];
		try{
			foreach($removedIds as $id){
				$phase0[] = [$q . "delete_area", ["id" => $id]];
				$phase0[] = [$q . "delete_members", ["id" => $id]];
			}
			foreach($dirty as $id => $area){
				$phase0[] = [$q . "upsert_area", AreaSerializer::toRow($area, $now)];
				$phase0[] = [$q . "delete_members", ["id" => (string) $id]];
				foreach($area->getMembers() as $playerId => $perms){
					$phase1[] = [$q . "insert_member", [
						"area_id" => (string) $id,
						"player_id" => (string) $playerId,
						"permissions" => json_encode($perms, JSON_THROW_ON_ERROR),
					]];
				}
			}
		}catch(Throwable $e){
			if($onError !== null){
				$onError($e);
				return;
			}
			throw $e;
		}
		$this->batches->enqueue([[$phase0, $phase1], $onSuccess, $onError]);
		$this->pump();
	}

	public function flush() : void{
		$this->connector->waitAll();
	}

	// ------------------------------------------------------------------ ejecución por lotes

	private function pump() : void{
		if($this->running || $this->batches->isEmpty()){
			return;
		}
		$this->running = true;
		[$phases, $onSuccess, $onError] = $this->batches->dequeue();
		$this->runPhases($phases, function() use ($onSuccess) : void{
			$this->running = false;
			$onSuccess?->__invoke();
			$this->pump();
		}, function(Throwable $e) use ($onError) : void{
			$this->running = false;
			$onError?->__invoke($e);
			$this->pump();
		});
	}

	/**
	 * @param list<list<array{string, array<string, mixed>}>> $phases
	 */
	private function runPhases(array $phases, Closure $onSuccess, Closure $onError) : void{
		$phase = array_shift($phases);
		if($phase === null){
			$onSuccess();
			return;
		}
		if($phase === []){
			$this->runPhases($phases, $onSuccess, $onError);
			return;
		}
		$state = new \stdClass();
		$state->pending = count($phase);
		$state->failed = false;
		foreach($phase as [$name, $args]){
			$this->connector->executeChange($name, $args, function() use ($state, $phases, $onSuccess, $onError) : void{
				if(--$state->pending === 0 && !$state->failed){
					$this->runPhases($phases, $onSuccess, $onError);
				}
			}, function(Throwable $e) use ($state, $onError) : void{
				--$state->pending;
				if(!$state->failed){
					$state->failed = true;
					$onError($e);
				}
			});
		}
	}

	// ------------------------------------------------------------------ SQL

	/**
	 * Archivo de statements (formato PSF de libasynql) para el dialecto y prefijo de esta instancia.
	 * El DDL y REPLACE INTO son compatibles con SQLite y MySQL; el dialecto solo cambia la cabecera.
	 */
	public function buildSql() : string{
		$a = $this->tAreas;
		$m = $this->tMembers;
		$vars = static function(string ...$lines) : string{
			$out = "";
			foreach($lines as $l){
				$out .= "-- #        :$l\n";
			}
			return $out;
		};
		$cols = "id, name, world, min_x, min_y, min_z, max_x, max_y, max_z, ignore_y, world_wide, priority, owner, parent, permissions, properties, created_at, updated_at";
		$vals = ":id, :name, :world, :min_x, :min_y, :min_z, :max_x, :max_y, :max_z, :ignore_y, :world_wide, :priority, :owner, :parent, :permissions, :properties, :created_at, :updated_at";

		return "-- #! {$this->dialect}\n"
			. "-- #{ {$this->q}init_areas\n"
			. "CREATE TABLE IF NOT EXISTS $a (\n"
			. "  id VARCHAR(190) NOT NULL PRIMARY KEY,\n  name TEXT NOT NULL,\n  world VARCHAR(190) NOT NULL,\n"
			. "  min_x BIGINT NOT NULL, min_y BIGINT NOT NULL, min_z BIGINT NOT NULL,\n"
			. "  max_x BIGINT NOT NULL, max_y BIGINT NOT NULL, max_z BIGINT NOT NULL,\n"
			. "  ignore_y INT NOT NULL, world_wide INT NOT NULL, priority INT NOT NULL,\n"
			. "  owner VARCHAR(64) NOT NULL, parent VARCHAR(190) NOT NULL,\n"
			. "  permissions TEXT NOT NULL, properties TEXT NOT NULL,\n"
			. "  created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL\n);\n"
			. "-- #}\n"
			. "-- #{ {$this->q}init_members\n"
			. "CREATE TABLE IF NOT EXISTS $m (\n"
			. "  area_id VARCHAR(190) NOT NULL, player_id VARCHAR(64) NOT NULL, permissions TEXT NOT NULL,\n"
			. "  PRIMARY KEY (area_id, player_id)\n);\n"
			. "-- #}\n"
			. "-- #{ {$this->q}select_areas\nSELECT * FROM $a;\n-- #}\n"
			. "-- #{ {$this->q}select_members\nSELECT * FROM $m;\n-- #}\n"
			. "-- #{ {$this->q}upsert_area\n"
			. $vars("id string", "name string", "world string", "min_x int", "min_y int", "min_z int", "max_x int", "max_y int", "max_z int",
				"ignore_y int", "world_wide int", "priority int", "owner string", "parent string", "permissions string", "properties string",
				"created_at int", "updated_at int")
			. "REPLACE INTO $a ($cols) VALUES ($vals);\n-- #}\n"
			. "-- #{ {$this->q}delete_area\n" . $vars("id string") . "DELETE FROM $a WHERE id = :id;\n-- #}\n"
			. "-- #{ {$this->q}delete_members\n" . $vars("id string") . "DELETE FROM $m WHERE area_id = :id;\n-- #}\n"
			. "-- #{ {$this->q}insert_member\n" . $vars("area_id string", "player_id string", "permissions string")
			. "REPLACE INTO $m (area_id, player_id, permissions) VALUES (:area_id, :player_id, :permissions);\n-- #}\n";
	}
}
