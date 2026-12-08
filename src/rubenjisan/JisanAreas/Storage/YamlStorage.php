<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Storage;

use Closure;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\StorageException;
use Throwable;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function unlink;
use function yaml_emit;
use function yaml_parse;
use const YAML_UTF8_ENCODING;

/**
 * Almacenamiento en areas.yml (estático). Escritura atómica: archivo temporal + rename.
 * El archivo vive en el dataFolder del PLUGIN DUEÑO (ruta configurable).
 *
 * Formato:
 *   version: 1
 *   areas:
 *     <id>: { world, name?, min: [x,y,z], max: [x,y,z], ignoreY?, worldWide?, priority, owner?, parent?,
 *             members: {uuid: {permiso: bool}}, permissions: {permiso: bool}, properties: {...}, createdAt }
 */
final class YamlStorage implements AreaStorage{

	public function __construct(private string $path){
	}

	/** Ruta por defecto: <dataFolder>/areas.yml */
	public static function inFolder(string $dataFolder, string $fileName = "areas.yml") : self{
		return new self(rtrim($dataFolder, "/\\") . DIRECTORY_SEPARATOR . $fileName);
	}

	public function getPath() : string{ return $this->path; }

	public function bind(string $pluginName) : void{
		// Nada que derivar: el archivo vive en el dataFolder del plugin dueño.
	}

	public function load(Closure $onLoaded, Closure $onError, Closure $onWarning) : void{
		if(!is_file($this->path)){
			$onLoaded([]);
			return;
		}
		$raw = @file_get_contents($this->path);
		if($raw === false){
			$onError(new StorageException("No se pudo leer {$this->path}"));
			return;
		}
		$parsed = $raw === "" ? [] : @yaml_parse($raw);
		if($parsed === false || ($parsed !== null && !is_array($parsed))){
			$onError(new StorageException("{$this->path} no es un YAML válido"));
			return;
		}
		$areasData = $parsed["areas"] ?? [];
		if(!is_array($areasData)){
			$onError(new StorageException("{$this->path}: la clave 'areas' debe ser un mapa"));
			return;
		}
		$areas = [];
		foreach($areasData as $id => $data){
			try{
				$areas[] = AreaSerializer::fromArray((string) $id, $data);
			}catch(AreaException $e){
				$onWarning($e->getMessage());
			}
		}
		$onLoaded($areas);
	}

	public function save(array $dirty, array $removedIds, array $all, ?Closure $onSuccess = null, ?Closure $onError = null) : void{
		try{
			$areas = [];
			foreach($all as $id => $area){
				$areas[(string) $id] = AreaSerializer::toArray($area);
			}
			$yaml = yaml_emit(["version" => 1, "areas" => $areas], YAML_UTF8_ENCODING);
			$dir = dirname($this->path);
			if(!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)){
				throw new StorageException("No se pudo crear la carpeta $dir");
			}
			$tmp = $this->path . ".tmp";
			if(file_put_contents($tmp, $yaml) === false){
				throw new StorageException("No se pudo escribir $tmp");
			}
			if(!rename($tmp, $this->path)){
				@unlink($tmp);
				throw new StorageException("No se pudo reemplazar {$this->path}");
			}
		}catch(Throwable $e){
			if($onError !== null){
				$onError($e);
				return;
			}
			throw $e;
		}
		$onSuccess?->__invoke();
	}

	public function flush() : void{
		// La escritura es síncrona: nada pendiente.
	}

	public function isAsync() : bool{
		return false;
	}
}
