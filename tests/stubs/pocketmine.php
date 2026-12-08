<?php

declare(strict_types=1);

// Stubs MÍNIMOS de PocketMine-MP, solo para poder ejecutar los tests de integración sin el servidor.
// Con pocketmine/pocketmine-mp instalado (composer install --dev) estas clases NO se cargan: se usan las reales.

namespace pocketmine\math {
	class Vector3{
		public function __construct(public float|int $x = 0, public float|int $y = 0, public float|int $z = 0){}

		public function getFloorX() : int{ return (int) floor($this->x); }

		public function getFloorY() : int{ return (int) floor($this->y); }

		public function getFloorZ() : int{ return (int) floor($this->z); }
	}
}

namespace pocketmine\world {
	use pocketmine\math\Vector3;

	class World{
		public function __construct(private string $folder, private int $minY = -64, private int $maxY = 320){}

		public function getFolderName() : string{ return $this->folder; }

		public function getMinY() : int{ return $this->minY; }

		public function getMaxY() : int{ return $this->maxY; }

		public function getTile(Vector3 $pos) : mixed{ return null; }
	}

	class Position extends Vector3{
		public function __construct(float|int $x, float|int $y, float|int $z, protected ?World $world){
			parent::__construct($x, $y, $z);
		}

		public function getWorld() : World{ return $this->world; }
	}

	class WorldManager{
		/** @var array<string, true> */
		public array $existing = [];

		public function isWorldLoaded(string $name) : bool{ return isset($this->existing[$name]); }

		public function isWorldGenerated(string $name) : bool{ return isset($this->existing[$name]); }
	}
}

namespace pocketmine\entity {
	use pocketmine\world\Position;
	use pocketmine\world\World;

	class Location extends Position{
		public function __construct(float|int $x, float|int $y, float|int $z, ?World $world, public float $yaw = 0.0, public float $pitch = 0.0){
			parent::__construct($x, $y, $z, $world);
		}
	}
}

namespace pocketmine\player {
	use pocketmine\world\Position;

	class FakeUuid{
		public function __construct(private string $id){}

		public function toString() : string{ return $this->id; }
	}

	class Player{
		public bool $admin = false;

		public function __construct(private string $uuid, private Position $pos){}

		public function getUniqueId() : FakeUuid{ return new FakeUuid($this->uuid); }

		public function getPosition() : Position{ return $this->pos; }

		public function setPosition(Position $p) : void{ $this->pos = $p; }
	}
}

namespace pocketmine\event {
	class EventPriority{
		public const LOWEST = 0;
		public const LOW = 1;
		public const NORMAL = 2;
		public const HIGH = 3;
		public const HIGHEST = 4;
		public const MONITOR = 5;
	}

	class Event{
		private bool $cancelled = false;

		public function cancel() : void{ $this->cancelled = true; }

		public function isCancelled() : bool{ return $this->cancelled; }
	}
}

namespace pocketmine\event\block {
	use pocketmine\event\Event;
	use pocketmine\player\Player;
	use pocketmine\world\Position;

	class FakeBlock{
		public function __construct(private Position $pos){}

		public function getPosition() : Position{ return $this->pos; }
	}

	class BlockBreakEvent extends Event{
		public function __construct(private Player $player, private FakeBlock $block){}

		public function getPlayer() : Player{ return $this->player; }

		public function getBlock() : FakeBlock{ return $this->block; }
	}
}

namespace pocketmine\event\player {
	use pocketmine\event\Event;
	use pocketmine\player\Player;

	class PlayerQuitEvent extends Event{
		public function __construct(private Player $player){}

		public function getPlayer() : Player{ return $this->player; }
	}
}

namespace pocketmine\event\plugin {
	use pocketmine\event\Event;
	use pocketmine\plugin\Plugin;

	class PluginDisableEvent extends Event{
		public function __construct(private Plugin $plugin){}

		public function getPlugin() : Plugin{ return $this->plugin; }
	}
}

namespace pocketmine\scheduler {
	class ClosureTask{
		public function __construct(private \Closure $closure){}

		public function onRun() : void{ ($this->closure)(); }
	}

	class TaskScheduler{
		/** @var list<array{ClosureTask, int}> */
		public array $repeating = [];

		public function scheduleRepeatingTask(ClosureTask $task, int $period) : void{
			$this->repeating[] = [$task, $period];
		}

		/** Simula UN ciclo de todas las tareas repetitivas. */
		public function runAll() : void{
			foreach($this->repeating as [$t, $_]){
				$t->onRun();
			}
		}
	}
}

namespace pocketmine\plugin {
	use pocketmine\scheduler\TaskScheduler;

	interface Plugin{
		public function isEnabled() : bool;

		public function getName() : string;

		public function getDataFolder() : string;

		public function getLogger() : mixed;

		public function getScheduler() : TaskScheduler;
	}

	class PluginManager{
		/** @var list<array{string, \Closure, int, Plugin}> */
		public array $handlers = [];

		public function registerEvent(string $event, \Closure $handler, int $priority, Plugin $plugin, bool $handleCancelled = false) : void{
			$this->handlers[] = [$event, $handler, $priority, $plugin];
		}

		/** Dispara un evento como lo haría PocketMine: por prioridad ascendente, respetando la herencia de clases. */
		public function fire(object $event) : void{
			$matching = array_filter($this->handlers, static fn(array $h) : bool => $event instanceof $h[0]);
			usort($matching, static fn(array $a, array $b) : int => $a[2] <=> $b[2]);
			foreach($matching as [$_, $closure, $__, $___]){
				if($event instanceof \pocketmine\event\Event && $event->isCancelled()){
					continue;
				}
				$closure($event);
			}
		}
	}
}

namespace pocketmine {
	use pocketmine\plugin\PluginManager;
	use pocketmine\world\WorldManager;

	class Server{
		private static ?Server $instance = null;
		public PluginManager $pm;
		public WorldManager $wm;

		public function __construct(){
			$this->pm = new PluginManager();
			$this->wm = new WorldManager();
		}

		public static function getInstance() : Server{ return self::$instance ??= new Server(); }

		public static function reset() : Server{ return self::$instance = new Server(); }

		public function getPluginManager() : PluginManager{ return $this->pm; }

		public function getWorldManager() : WorldManager{ return $this->wm; }
	}
}
