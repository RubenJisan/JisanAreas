<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Protection;

use Closure;
use pocketmine\block\tile\Container;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\player\PlayerDropItemEvent;
use pocketmine\event\player\PlayerEntityInteractEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use rubenjisan\JisanAreas\AreaPermission;
use rubenjisan\JisanAreas\AreaService;
use rubenjisan\JisanAreas\Exception\UnknownPermissionException;

/**
 * Listeners de protección ya hechos. Se activan con AreaService::enableListener() y NO existen hasta entonces.
 *
 * Eficiencia: solo se registra un handler por clase de evento necesaria (según los permisos pedidos), cada handler
 * sale en O(1) si el mundo no tiene áreas, y la resolución usa el índice espacial (sin recorrer todas las áreas).
 * Los handlers corren a prioridad HIGH y no procesan eventos ya cancelados.
 *
 * Mapa permiso -> evento:
 *   block.break     BlockBreakEvent
 *   block.place     BlockPlaceEvent (cada bloque de la transacción)
 *   block.interact  PlayerInteractEvent clic derecho en bloque (que no sea un contenedor)
 *   container.open  PlayerInteractEvent clic derecho en un bloque con Tile Container
 *   entity.interact PlayerEntityInteractEvent
 *   attack.player   EntityDamageByEntityEvent, jugador -> jugador (se comprueba al atacante, en la posición de la víctima)
 *   attack.entity   EntityDamageByEntityEvent, jugador -> otra entidad
 *   damage.receive  EntityDamageEvent a un jugador (toda causa, incluida la de by-entity); se comprueba a la víctima
 *   item.drop       PlayerDropItemEvent
 *   item.pickup     EntityItemPickupEvent cuando recoge un jugador
 * (area.enter no tiene evento: úsalo con can() desde tu propia lógica.)
 *
 * Sobrescribir: override($permiso, fn(Event $event, AreaService $areas): void) REEMPLAZA por completo el manejo por
 * defecto de ese permiso; la lambda decide si cancela el evento, qué mensaje mostrar, etc.
 */
final class ProtectionListener{

	/** @var array<string, Closure> */
	private array $overrides = [];
	/** @var array<string, true> grupos de evento ya registrados */
	private array $registeredGroups = [];

	private const GROUPS = [
		"break" => [AreaPermission::BLOCK_BREAK],
		"place" => [AreaPermission::BLOCK_PLACE],
		"interact" => [AreaPermission::BLOCK_INTERACT, AreaPermission::CONTAINER_OPEN],
		"entityInteract" => [AreaPermission::ENTITY_INTERACT],
		"attack" => [AreaPermission::ATTACK_PLAYER, AreaPermission::ATTACK_ENTITY],
		"damage" => [AreaPermission::DAMAGE_RECEIVE],
		"drop" => [AreaPermission::ITEM_DROP],
		"pickup" => [AreaPermission::ITEM_PICKUP],
	];

	public function __construct(private AreaService $service, private Plugin $plugin){
	}

	/**
	 * Sobrescribe el manejo de un permiso con una lambda. Puede llamarse antes o después de enableListener().
	 * null/"" no hacen nada.
	 *
	 * @param Closure(\pocketmine\event\Event, AreaService): void $handler
	 */
	public function override(?string $permission, ?Closure $handler) : self{
		if($permission === null || $permission === "" || $handler === null){
			return $this;
		}
		if(!AreaPermission::isValidId($permission)){
			throw new UnknownPermissionException("Id de permiso inválido '$permission'");
		}
		$this->overrides[$permission] = $handler;
		return $this;
	}

	/** Quita una sobrescritura y vuelve al manejo por defecto. */
	public function removeOverride(string $permission) : self{
		unset($this->overrides[$permission]);
		return $this;
	}

	/**
	 * @internal Lo llama AreaService::enableListener().
	 * @param list<string>|null $permissions
	 */
	public function register(?array $permissions) : void{
		$wanted = $permissions ?? AreaPermission::all();
		foreach(self::GROUPS as $group => $perms){
			if(isset($this->registeredGroups[$group])){
				continue;
			}
			foreach($perms as $p){
				if(\in_array($p, $wanted, true)){
					$this->registeredGroups[$group] = true;
					$this->registerGroup($group);
					break;
				}
			}
		}
	}

	private function registerGroup(string $group) : void{
		$pm = Server::getInstance()->getPluginManager();
		$prio = EventPriority::HIGH;
		switch($group){
			case "break":
				$pm->registerEvent(BlockBreakEvent::class, function(BlockBreakEvent $e) : void{
					$perm = AreaPermission::BLOCK_BREAK;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					$pos = $e->getBlock()->getPosition();
					if(!$this->service->can($e->getPlayer(), $pos, $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
			case "place":
				$pm->registerEvent(BlockPlaceEvent::class, function(BlockPlaceEvent $e) : void{
					$perm = AreaPermission::BLOCK_PLACE;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					$world = $e->getBlockAgainst()->getPosition()->getWorld()->getFolderName();
					foreach($e->getTransaction()->getBlocks() as [$x, $y, $z, $_]){
						if(!$this->service->canXYZ($e->getPlayer(), $world, $x, $y, $z, $perm)){
							$e->cancel();
							return;
						}
					}
				}, $prio, $this->plugin);
				break;
			case "interact":
				$pm->registerEvent(PlayerInteractEvent::class, function(PlayerInteractEvent $e) : void{
					if($e->getAction() !== PlayerInteractEvent::RIGHT_CLICK_BLOCK){
						return;
					}
					$pos = $e->getBlock()->getPosition();
					$world = $pos->getWorld();
					$perm = AreaPermission::BLOCK_INTERACT;
					if($this->service->hasAreasIn($world->getFolderName()) && $world->getTile($pos) instanceof Container){
						$perm = AreaPermission::CONTAINER_OPEN;
					}
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					if(!$this->service->can($e->getPlayer(), $pos, $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
			case "entityInteract":
				$pm->registerEvent(PlayerEntityInteractEvent::class, function(PlayerEntityInteractEvent $e) : void{
					$perm = AreaPermission::ENTITY_INTERACT;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					if(!$this->service->can($e->getPlayer(), $e->getEntity()->getPosition(), $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
			case "attack":
				$pm->registerEvent(EntityDamageByEntityEvent::class, function(EntityDamageByEntityEvent $e) : void{
					$damager = $e->getDamager();
					if(!($damager instanceof Player)){
						return;
					}
					$victim = $e->getEntity();
					$perm = $victim instanceof Player ? AreaPermission::ATTACK_PLAYER : AreaPermission::ATTACK_ENTITY;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					if(!$this->service->can($damager, $victim->getPosition(), $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
			case "damage":
				$pm->registerEvent(EntityDamageEvent::class, function(EntityDamageEvent $e) : void{
					$victim = $e->getEntity();
					if(!($victim instanceof Player)){
						return;
					}
					$perm = AreaPermission::DAMAGE_RECEIVE;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					if(!$this->service->can($victim, $victim->getPosition(), $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
			case "drop":
				$pm->registerEvent(PlayerDropItemEvent::class, function(PlayerDropItemEvent $e) : void{
					$perm = AreaPermission::ITEM_DROP;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					if(!$this->service->can($e->getPlayer(), $e->getPlayer()->getPosition(), $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
			case "pickup":
				$pm->registerEvent(EntityItemPickupEvent::class, function(EntityItemPickupEvent $e) : void{
					$player = $e->getEntity();
					if(!($player instanceof Player)){
						return;
					}
					$perm = AreaPermission::ITEM_PICKUP;
					if(isset($this->overrides[$perm])){ ($this->overrides[$perm])($e, $this->service); return; }
					if(!$this->service->can($player, $player->getPosition(), $perm)){
						$e->cancel();
					}
				}, $prio, $this->plugin);
				break;
		}
	}
}
