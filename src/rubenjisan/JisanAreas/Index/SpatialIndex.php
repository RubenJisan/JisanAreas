<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Index;

use LogicException;
use SplQueue;
use rubenjisan\JisanAreas\Area;
use function array_splice;
use function count;
use function spl_object_id;
use function usort;

/**
 * Índice espacial por MUNDO y por CHUNK. Desacoplado de PocketMine (solo enteros, strings y Area).
 *
 * Diseño:
 *  - chunks[mundo][claveChunk] = Area[] ordenada por prioridad (clave = (cx << 32) | cz, enteros, sin strings).
 *  - Las áreas que tocan más de $largeThreshold chunks NO se indexan por chunk: van a large[mundo] (ordenada).
 *  - Candidatas de un chunk = chunks + large. Esa fusión (ya ordenada) se cachea de forma perezosa por chunk,
 *    con tope de $cacheLimit entradas (expulsión FIFO) y se invalida al cambiar cualquier área que la afecte.
 *  - Orden: prioridad desc, menor volumen, orden de inserción (determinista).
 *
 * Complejidad de consulta: O(1) promedio por hash + O(k) con k = áreas candidatas de ese chunk.
 * Reindexar un área cuesta O(chunks que toca) y solo toca esa área.
 */
final class SpatialIndex{

	/** @var array<string, array<int, list<Area>>> */
	private array $chunks = [];
	/** @var array<string, list<Area>> */
	private array $large = [];
	/** @var array<string, array<int, list<Area>>> */
	private array $cache = [];
	private int $cacheSize = 0;
	/** @var SplQueue<array{string, int}> */
	private SplQueue $cacheFifo;
	/** @var array<int, array{string, int, int, int, int, bool}> spl_object_id => [mundo, cx0, cx1, cz0, cz1, grande] */
	private array $entries = [];

	private bool $bulk = false;
	/** @var array<string, array<int, true>> */
	private array $bulkDirtyChunks = [];
	/** @var array<string, true> */
	private array $bulkDirtyLarge = [];

	public function __construct(
		private int $largeThreshold = 256,
		private int $cacheLimit = 4096
	){
		if($largeThreshold < 1 || $cacheLimit < 1){
			throw new \InvalidArgumentException("largeThreshold y cacheLimit deben ser >= 1");
		}
		$this->cacheFifo = new SplQueue();
	}

	public function getLargeThreshold() : int{ return $this->largeThreshold; }

	public function getCacheLimit() : int{ return $this->cacheLimit; }

	/** Clave entera de un chunk (cx y cz empaquetados en 64 bits). */
	public static function chunkKey(int $cx, int $cz) : int{
		return (($cx & 0xFFFFFFFF) << 32) | ($cz & 0xFFFFFFFF);
	}

	/** Orden total: prioridad desc, volumen asc, orden de inserción asc. */
	public static function compare(Area $a, Area $b) : int{
		return ($b->getPriority() <=> $a->getPriority())
			?: ($a->getVolume() <=> $b->getVolume())
			?: ($a->getSeq() <=> $b->getSeq());
	}

	// ------------------------------------------------------------------ escritura

	/** Inicia una carga en lote: add() no ordena ni invalida cachés hasta endBulk(). Las consultas no son válidas en medio. */
	public function beginBulk() : void{
		$this->bulk = true;
	}

	public function endBulk() : void{
		if(!$this->bulk){
			return;
		}
		$this->bulk = false;
		foreach($this->bulkDirtyChunks as $world => $keys){
			foreach($keys as $key => $_){
				if(isset($this->chunks[$world][$key])){
					usort($this->chunks[$world][$key], self::compare(...));
				}
			}
		}
		foreach($this->bulkDirtyLarge as $world => $_){
			if(isset($this->large[$world])){
				usort($this->large[$world], self::compare(...));
			}
			$this->dropWorldCache($world);
		}
		foreach($this->bulkDirtyChunks as $world => $keys){
			foreach($keys as $key => $_){
				$this->dropCache($world, $key);
			}
		}
		$this->bulkDirtyChunks = [];
		$this->bulkDirtyLarge = [];
	}

	public function add(Area $area) : void{
		$id = spl_object_id($area);
		if(isset($this->entries[$id])){
			throw new LogicException("El área '{$area->getId()}' ya está indexada");
		}
		$world = $area->getWorld();

		if($area->isWorldWide() || $area->getChunkCount() > $this->largeThreshold){
			$this->entries[$id] = [$world, 0, 0, 0, 0, true];
			if($this->bulk){
				$this->large[$world][] = $area;
				$this->bulkDirtyLarge[$world] = true;
			}else{
				$this->insertSorted($this->large[$world], $area);
				$this->dropWorldCache($world);
			}
			return;
		}

		$cx0 = $area->getMinX() >> 4;
		$cx1 = $area->getMaxX() >> 4;
		$cz0 = $area->getMinZ() >> 4;
		$cz1 = $area->getMaxZ() >> 4;
		$this->entries[$id] = [$world, $cx0, $cx1, $cz0, $cz1, false];
		for($cx = $cx0; $cx <= $cx1; ++$cx){
			for($cz = $cz0; $cz <= $cz1; ++$cz){
				$key = self::chunkKey($cx, $cz);
				if($this->bulk){
					$this->chunks[$world][$key][] = $area;
					$this->bulkDirtyChunks[$world][$key] = true;
				}else{
					$this->insertSorted($this->chunks[$world][$key], $area);
					$this->dropCache($world, $key);
				}
			}
		}
	}

	public function remove(Area $area) : void{
		$id = spl_object_id($area);
		if(!isset($this->entries[$id])){
			return;
		}
		[$world, $cx0, $cx1, $cz0, $cz1, $isLarge] = $this->entries[$id];
		unset($this->entries[$id]);

		if($isLarge){
			$this->large[$world] = $this->without($this->large[$world] ?? [], $area);
			if($this->large[$world] === []){
				unset($this->large[$world]);
			}
			$this->dropWorldCache($world);
			return;
		}
		for($cx = $cx0; $cx <= $cx1; ++$cx){
			for($cz = $cz0; $cz <= $cz1; ++$cz){
				$key = self::chunkKey($cx, $cz);
				$list = $this->without($this->chunks[$world][$key] ?? [], $area);
				if($list === []){
					unset($this->chunks[$world][$key]);
				}else{
					$this->chunks[$world][$key] = $list;
				}
				$this->dropCache($world, $key);
			}
		}
		if(($this->chunks[$world] ?? null) === []){
			unset($this->chunks[$world]);
		}
	}

	/**
	 * Reindexa SOLO esta área (límites, mundo o prioridad cambiados). Usa la huella con la que se indexó.
	 */
	public function update(Area $area) : void{
		$this->remove($area);
		$this->add($area);
	}

	public function has(Area $area) : bool{
		return isset($this->entries[spl_object_id($area)]);
	}

	public function clear() : void{
		$this->chunks = [];
		$this->large = [];
		$this->cache = [];
		$this->cacheSize = 0;
		$this->cacheFifo = new SplQueue();
		$this->entries = [];
		$this->bulk = false;
		$this->bulkDirtyChunks = [];
		$this->bulkDirtyLarge = [];
	}

	// ------------------------------------------------------------------ consulta (ruta caliente)

	/** ¿Hay alguna área indexada en ese mundo? Descarte inmediato para el camino más común. */
	public function hasWorld(string $world) : bool{
		return isset($this->chunks[$world]) || isset($this->large[$world]);
	}

	/**
	 * Candidatas (ya ordenadas) del chunk que contiene el bloque (x, z). Devuelve una referencia al array interno,
	 * sin copiar. Solo lectura.
	 *
	 * @return list<Area>
	 */
	public function candidatesAt(string $world, int $x, int $z) : array{
		return $this->candidatesForChunk($world, $x >> 4, $z >> 4);
	}

	/**
	 * @return list<Area>
	 */
	public function candidatesForChunk(string $world, int $cx, int $cz) : array{
		$large = $this->large[$world] ?? null;
		$key = (($cx & 0xFFFFFFFF) << 32) | ($cz & 0xFFFFFFFF);
		if($large === null){
			return $this->chunks[$world][$key] ?? [];
		}
		$list = $this->chunks[$world][$key] ?? null;
		if($list === null){
			return $large;
		}
		return $this->cache[$world][$key] ?? $this->buildCache($world, $key, $list, $large);
	}

	/** El área de mayor prioridad que contiene el punto, o null. Sin asignaciones. */
	public function getAreaAt(string $world, int $x, int $y, int $z) : ?Area{
		foreach($this->candidatesAt($world, $x, $z) as $area){
			if($area->containsXYZ($world, $x, $y, $z)){
				return $area;
			}
		}
		return null;
	}

	/**
	 * Todas las áreas que contienen el punto, ordenadas por prioridad.
	 *
	 * @return list<Area>
	 */
	public function getAreasAt(string $world, int $x, int $y, int $z) : array{
		$out = [];
		foreach($this->candidatesAt($world, $x, $z) as $area){
			if($area->containsXYZ($world, $x, $y, $z)){
				$out[] = $area;
			}
		}
		return $out;
	}

	public function isInArea(string $world, int $x, int $y, int $z, ?string $areaId = null) : bool{
		foreach($this->candidatesAt($world, $x, $z) as $area){
			if($area->containsXYZ($world, $x, $y, $z) && ($areaId === null || $area->getId() === $areaId)){
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array{chunkEntries: int, indexedAreas: int, largeAreas: int, cacheEntries: int}
	 */
	public function getStats() : array{
		$chunkEntries = 0;
		foreach($this->chunks as $keys){
			$chunkEntries += count($keys);
		}
		$large = 0;
		foreach($this->large as $list){
			$large += count($list);
		}
		return ["chunkEntries" => $chunkEntries, "indexedAreas" => count($this->entries), "largeAreas" => $large, "cacheEntries" => $this->cacheSize];
	}

	// ------------------------------------------------------------------ interno

	/**
	 * @param list<Area> $list
	 */
	private function insertSorted(?array &$list, Area $area) : void{
		$list ??= [];
		$n = count($list);
		$i = 0;
		while($i < $n && self::compare($list[$i], $area) <= 0){
			++$i;
		}
		array_splice($list, $i, 0, [$area]);
	}

	/**
	 * @param list<Area> $list
	 * @return list<Area>
	 */
	private function without(array $list, Area $area) : array{
		$out = [];
		foreach($list as $a){
			if($a !== $area){
				$out[] = $a;
			}
		}
		return $out;
	}

	/**
	 * @param list<Area> $a
	 * @param list<Area> $b
	 * @return list<Area>
	 */
	private function buildCache(string $world, int $key, array $a, array $b) : array{
		$merged = [];
		$i = $j = 0;
		$na = count($a);
		$nb = count($b);
		while($i < $na && $j < $nb){
			$merged[] = self::compare($a[$i], $b[$j]) <= 0 ? $a[$i++] : $b[$j++];
		}
		while($i < $na){
			$merged[] = $a[$i++];
		}
		while($j < $nb){
			$merged[] = $b[$j++];
		}

		while($this->cacheSize >= $this->cacheLimit && !$this->cacheFifo->isEmpty()){
			[$w, $k] = $this->cacheFifo->dequeue();
			if(isset($this->cache[$w][$k])){
				unset($this->cache[$w][$k]);
				--$this->cacheSize;
				if($this->cache[$w] === []){
					unset($this->cache[$w]);
				}
				break;
			}
		}
		$this->cache[$world][$key] = $merged;
		$this->cacheFifo->enqueue([$world, $key]);
		++$this->cacheSize;
		if(count($this->cacheFifo) > 4 * $this->cacheLimit){
			$this->compactFifo();
		}
		return $merged;
	}

	private function compactFifo() : void{
		$fifo = new SplQueue();
		foreach($this->cache as $w => $keys){
			foreach($keys as $k => $_){
				$fifo->enqueue([$w, $k]);
			}
		}
		$this->cacheFifo = $fifo;
	}

	private function dropCache(string $world, int $key) : void{
		if(isset($this->cache[$world][$key])){
			unset($this->cache[$world][$key]);
			--$this->cacheSize;
			if($this->cache[$world] === []){
				unset($this->cache[$world]);
			}
		}
	}

	private function dropWorldCache(string $world) : void{
		if(isset($this->cache[$world])){
			$this->cacheSize -= count($this->cache[$world]);
			unset($this->cache[$world]);
		}
	}
}
