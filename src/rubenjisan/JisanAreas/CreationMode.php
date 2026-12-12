<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

use Closure;
use InvalidArgumentException;
use pocketmine\entity\Location;
use pocketmine\player\Player;
use rubenjisan\JisanAreas\Exception\AreaException;
use Throwable;

/**
 * Sesión de creación de un área para UN jugador. Se obtiene con AreaService::enableCreationMode().
 *
 * Flujo: el siguiente bloque que el jugador rompa es pos1 (el bloque NO se destruye); el siguiente es pos2 y en ese
 * momento se crea el área (o se ejecuta onCreate si se definió) y la sesión termina. Si pos2 queda en otro mundo que
 * pos1, ese golpe se toma como nueva pos1.
 *
 * Sin onCreate: se registra el área con el builder de datos. El id es opcional: si el builder no lo trae se genera uno
 * automático (ver AreaBuilder::setId()); se obtiene en onSuccess(Area).
 */
final class CreationMode{

	private ?Closure $onPos1 = null;
	private ?Closure $onCreate = null;
	private ?Closure $onSuccess = null;
	private ?Closure $onFail = null;
	private ?Location $pos1 = null;
	private bool $finished = false;

	public function __construct(
		private AreaService $service,
		private Player $player,
		private bool $fullHeight,
		private AreaBuilder $data
	){
	}

	/**
	 * Se ejecuta cada vez que el jugador elige pos1 (el bloque roto ya quedó guardado como pos1; el evento se cancela igual).
	 * Se vuelve a ejecutar si el jugador elige otra pos1 porque pos2 cayó en un mundo distinto. Ideal para mostrar un mensaje,
	 * una partícula, etc.
	 *
	 * Firma: fn(Player $player, Location $pos1): void
	 * Una excepción lanzada aquí se propaga al manejador del evento (PocketMine la registra en consola).
	 *
	 * @param Closure(Player, Location): void|null $callback
	 */
	public function onPos1(?Closure $callback) : self{
		if($callback !== null){
			$this->onPos1 = $callback;
		}
		return $this;
	}

	/**
	 * Sobrescribe lo que pasa al elegir la segunda posición. El builder recibido ya trae los límites y los datos dados;
	 * la lambda decide si registra (->register($servicio)), lo modifica antes, pide confirmación, etc.
	 *
	 * Firma: fn(Player $player, AreaBuilder $builder, Location $pos1, Location $pos2): void
	 * Una excepción lanzada aquí se propaga al manejador del evento (PocketMine la registra en consola).
	 *
	 * @param Closure(Player, AreaBuilder, Location, Location): void $callback
	 */
	public function onCreate(?Closure $callback) : self{
		if($callback !== null){
			$this->onCreate = $callback;
		}
		return $this;
	}

	/**
	 * Solo para la creación POR DEFECTO (sin onCreate): se llama cuando el área se registró.
	 * Firma: fn(Area $area): void
	 *
	 * @param (Closure(Area): void)|null $callback
	 */
	public function onSuccess(?Closure $callback) : self{
		if($callback !== null){
			$this->onSuccess = $callback;
		}
		return $this;
	}

	/**
	 * Solo para la creación POR DEFECTO (sin onCreate): se llama si no se pudo crear (id duplicado, se solapa
	 * con otra área si el builder tiene setDenyOverlap(true), etc.). Sin esta lambda se avisa en consola.
	 * Firma: fn(AreaException $motivo, ?Area $area): void  ($area es null si ni siquiera se pudo construir)
	 *
	 * @param (Closure(AreaException, ?Area): void)|null $callback
	 */
	public function onFail(?Closure $callback) : self{
		if($callback !== null){
			$this->onFail = $callback;
		}
		return $this;
	}

	public function getPlayer() : Player{ return $this->player; }

	public function getPos1() : ?Location{ return $this->pos1; }

	public function isFullHeight() : bool{ return $this->fullHeight; }

	public function isActive() : bool{ return !$this->finished; }

	/** Cancela la sesión (equivale a AreaService::disableCreationMode). */
	public function cancel() : void{
		$this->finished = true;
		$this->service->endCreationSession($this);
	}

	/** @internal Lo llama el listener de BlockBreakEvent del servicio. */
	public function handleBreak(Location $pos) : void{
		if($this->finished){
			return;
		}
		if($this->pos1 === null || $this->pos1->getWorld() !== $pos->getWorld()){
			$this->pos1 = $pos;
			if($this->onPos1 !== null){
				($this->onPos1)($this->player, $pos);
			}
			return;
		}
		$pos1 = $this->pos1;
		$this->finished = true;
		$this->service->endCreationSession($this);

		$builder = clone $this->data;
		$world = $pos->getWorld();
		if($this->fullHeight){
			// Todo el alto real del mundo (getMaxY() es exclusivo).
			$builder->setWorld($world->getFolderName())->setBounds(
				(int) \floor($pos1->x), $world->getMinY(), (int) \floor($pos1->z),
				(int) \floor($pos->x), $world->getMaxY() - 1, (int) \floor($pos->z)
			);
		}else{
			$builder->setPositions($pos1, $pos);
		}

		if($this->onCreate !== null){
			($this->onCreate)($this->player, $builder, $pos1, $pos);
			return;
		}
		try{
			$builder->register($this->service, $this->onSuccess, $this->onFail ?? function(AreaException $e) : void{
				$this->service->getPlugin()->getLogger()->warning("JisanAreas: no se pudo crear el área del modo creación: " . $e->getMessage());
			});
		}catch(AreaException|InvalidArgumentException $e){
			// build() puede fallar antes de llegar al servicio (límites, mundos distintos...): mismo aviso/lambda.
			if($this->onFail !== null){
				($this->onFail)($e instanceof AreaException ? $e : new \rubenjisan\JisanAreas\Exception\InvalidAreaException($e->getMessage(), 0, $e), null);
			}else{
				$this->service->getPlugin()->getLogger()->warning("JisanAreas: no se pudo crear el área del modo creación: " . $e->getMessage());
			}
		}
	}
}
