<?php

declare(strict_types=1);

namespace example;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\entity\Location;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaBuilder;
use rubenjisan\JisanAreas\AreaPermission;
use rubenjisan\JisanAreas\AreaService;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\AreaOverlapException;
use function count;

/**
 * Ejemplo mínimo: parcelas de jugadores con prioridad, permisos, miembros, propiedades y protección lista para usar.
 */
final class Main extends PluginBase{

	private AreaService $areas;

	protected function onEnable() : void{
		$this->areas = AreaService::create($this)
			->registerPermission("parcelas.abrir_cofres", false)               // permiso propio (antes de build)
			->setBypass(fn(Player $p) : bool => $p->hasPermission("jisanareasexample.admin"))
			->onAreaCreate(fn(Area $a) => $this->getLogger()->info("Área creada: " . $a->getId()))
			->build();

		// Protección ya hecha: romper/colocar/interactuar... según los permisos de cada área.
		$this->areas->enableListener()->override(AreaPermission::BLOCK_BREAK,
			function(BlockBreakEvent $e, AreaService $areas) : void{
				$player = $e->getPlayer();
				if(!$areas->can($player, $e->getBlock()->getPosition(), AreaPermission::BLOCK_BREAK)){
					$e->cancel();
					$player->sendMessage("§cEsta parcela no es tuya.");
				}
			});
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		if(!($sender instanceof Player) || count($args) === 0){
			return false;
		}
		$uuid = $this->areas->subjectId($sender);
		switch($args[0]){
			case "crear":
				// Modo creación: rompe un bloque (pos1) y otro (pos2). Alto completo del mundo.
				$id = ($args[1] ?? "") !== "" ? $args[1] : "parcela_" . $sender->getName();
				$data = Area::builder()->setId($id)->setOwner($uuid)->setPriority(10)
					->setPermission(AreaPermission::BLOCK_BREAK, false)       // los demás no pueden romper
					->setPermission(AreaPermission::BLOCK_PLACE, false)
					->setProperty("tipo", "parcela");
				$this->areas->enableCreationMode($sender, true, $data)
					->onPos1(fn(Player $p, Location $pos1) => $p->sendMessage("§aPos1 elegida: " . $pos1->getFloorX() . ", " . $pos1->getFloorZ() . ". Rompe otro bloque para pos2."))
					->onCreate(function(Player $p, AreaBuilder $b, Location $pos1, Location $pos2) : void{
						if($this->areas->wouldOverlap($pos1->getWorld()->getFolderName(), (int) $pos1->x, $pos1->getWorld()->getMinY(), (int) $pos1->z, (int) $pos2->x, $pos1->getWorld()->getMaxY(), (int) $pos2->z)){
							$p->sendMessage("§cEsa zona se solapa con otra parcela.");
							return;
						}
						$b->register($this->areas);
						$p->sendMessage("§aParcela creada.");
					});
				$sender->sendMessage("Rompe un bloque para pos1 y otro para pos2.");
				return true;
			case "reclamar":
				// Reclamo cuadrado de radio N alrededor del jugador; no se permite si toca otra parcela.
				$radius = (int) ($args[1] ?? 10);
				if($radius < 1 || $radius > 50){
					$sender->sendMessage("Usa un radio entre 1 y 50.");
					return true;
				}
				Area::builder()->setId("claim_" . $sender->getName())->setOwner($uuid)->setPriority(10)
					->setSquare($sender->getLocation(), $radius)          // todo el alto
					->setDenyOverlap(true)
					->setPermission(AreaPermission::BLOCK_BREAK, false)
					->setPermission(AreaPermission::BLOCK_PLACE, false)
					->register(
						$this->areas,
						onSuccess: fn(Area $a) => $sender->sendMessage("§aReclamaste " . ($radius * 2 + 1) . "x" . ($radius * 2 + 1) . " bloques."),
						onFail: function(AreaException $e, ?Area $a) use ($sender) : void{
							$sender->sendMessage($e instanceof AreaOverlapException
								? "§cNo se pudo reclamar: está dentro de otra área (" . $e->getConflicts()[0]->getId() . ")."
								: "§cNo se pudo reclamar: " . $e->getMessage());
						}
					);
				return true;
			case "info":
				$area = $this->areas->getAreaAt($sender);
				$sender->sendMessage($area === null ? "No estás en ninguna parcela." : "Parcela {$area->getId()} (prioridad {$area->getPriority()})");
				return true;
			case "miembro":
				$area = $this->areas->getAreaAt($sender);
				if($area === null || !$area->isOwner($uuid) || ($args[1] ?? "") === ""){
					$sender->sendMessage("Párate en tu parcela: /parcela miembro <jugador>");
					return true;
				}
				$other = $this->getServer()->getPlayerByPrefix($args[1]);
				if($other === null){
					$sender->sendMessage("Jugador no conectado.");
					return true;
				}
				$area->addMember($this->areas->subjectId($other), [
					AreaPermission::BLOCK_BREAK => true,
					AreaPermission::BLOCK_PLACE => true,
				]);
				$sender->sendMessage("{$other->getName()} ahora puede construir aquí.");
				return true;
			case "borrar":
				$area = $this->areas->getAreaAt($sender);
				if($area !== null && $area->isOwner($uuid)){
					$this->areas->removeArea($area);
					$sender->sendMessage("Parcela borrada.");
				}
				return true;
		}
		return false;
	}
}
