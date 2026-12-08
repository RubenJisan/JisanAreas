<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use Generator;
use Logger;
use poggit\libasynql\DataConnector;
use poggit\libasynql\generic\GenericStatementFileParser;
use poggit\libasynql\GenericStatement;
use poggit\libasynql\SqlError;
use SQLite3;

/**
 * DataConnector de prueba: usa el PARSER y el formateo REALES de libasynql, pero ejecuta cada query de inmediato sobre
 * SQLite3 (sin hilos). Sirve para validar el SQL de DatabaseStorage y su lógica de lotes.
 */
final class SqliteFakeConnector implements DataConnector{

	/** @var array<string, GenericStatement> */
	private array $queries = [];
	public int $executed = 0;

	public function __construct(private SQLite3 $db){}

	public function setLoggingQueries(bool $loggingQueries) : void{}

	public function isLoggingQueries() : bool{ return false; }

	public function setLogger(?Logger $logger) : void{}

	public function getLogger() : ?Logger{ return null; }

	public function loadQueryFile($fh, ?string $fileName = null) : void{
		$parser = new GenericStatementFileParser($fileName, $fh);
		$parser->parse();
		foreach($parser->getResults() as $stmt){
			if(isset($this->queries[$stmt->getName()])){
				throw new \InvalidArgumentException("Duplicate GenericStatement: {$stmt->getName()}");
			}
			$this->queries[$stmt->getName()] = $stmt;
		}
	}

	public function loadQuery(GenericStatement $stmt) : void{
		$this->queries[$stmt->getName()] = $stmt;
	}

	/** @return list<string> */
	private function sql(string $name, array $args) : array{
		$stmt = $this->queries[$name] ?? throw new \InvalidArgumentException("Query desconocida: $name");
		$out = [];
		return $stmt->format($args, null, $out);
	}

	private function run(string $name, array $args, ?callable $onError, callable $ok) : void{
		++$this->executed;
		try{
			foreach($this->sql($name, $args) as $q){
				if($this->db->exec($q) === false){
					throw new SqlError(SqlError::STAGE_EXECUTE, $this->db->lastErrorMsg(), $q, $args);
				}
			}
		}catch(\Throwable $e){
			if($onError === null){
				throw $e;
			}
			$onError($e);
			return;
		}
		$ok();
	}

	public function executeGeneric(string $queryName, array $args = [], ?callable $onSuccess = null, ?callable $onError = null) : void{
		$this->run($queryName, $args, $onError, static function() use ($onSuccess) : void{ $onSuccess?->__invoke(); });
	}

	public function executeChange(string $queryName, array $args = [], ?callable $onSuccess = null, ?callable $onError = null) : void{
		$this->run($queryName, $args, $onError, function() use ($onSuccess) : void{ $onSuccess?->__invoke($this->db->changes()); });
	}

	public function executeInsert(string $queryName, array $args = [], ?callable $onInserted = null, ?callable $onError = null) : void{
		$this->run($queryName, $args, $onError, function() use ($onInserted) : void{ $onInserted?->__invoke($this->db->lastInsertRowID(), $this->db->changes()); });
	}

	public function executeSelect(string $queryName, array $args = [], ?callable $onSelect = null, ?callable $onError = null) : void{
		++$this->executed;
		try{
			$rows = [];
			foreach($this->sql($queryName, $args) as $q){
				$res = $this->db->query($q);
				if($res === false){
					throw new SqlError(SqlError::STAGE_EXECUTE, $this->db->lastErrorMsg(), $q, $args);
				}
				while(($row = $res->fetchArray(SQLITE3_ASSOC)) !== false){
					$rows[] = $row;
				}
			}
		}catch(\Throwable $e){
			if($onError === null){
				throw $e;
			}
			$onError($e);
			return;
		}
		$onSelect?->__invoke($rows, []);
	}

	public function executeMulti(string $queryName, array $args, int $mode, ?callable $handler = null, ?callable $onError = null) : void{
		throw new \LogicException("no usado");
	}

	public function executeImplRaw(array $queries, array $args, array $modes, callable $handler, ?callable $onError) : void{
		throw new \LogicException("no usado");
	}

	public function asyncGeneric(string $queryName, array $args = []) : Generator{ throw new \LogicException("no usado"); }

	public function asyncChange(string $queryName, array $args = []) : Generator{ throw new \LogicException("no usado"); }

	public function asyncInsert(string $queryName, array $args = []) : Generator{ throw new \LogicException("no usado"); }

	public function asyncSelect(string $queryName, array $args = []) : Generator{ throw new \LogicException("no usado"); }

	public function asyncSelectWithInfo(string $queryName, array $args = []) : Generator{ throw new \LogicException("no usado"); }

	public function waitAll() : void{}

	public function close() : void{}
}
