<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use pocketmine\plugin\Plugin;
use pocketmine\scheduler\TaskScheduler;

final class RecLogger{

	/** @var list<string> */
	public array $log = [];

	public function info(string $m) : void{ $this->log[] = "info: $m"; }

	public function warning(string $m) : void{ $this->log[] = "warning: $m"; }

	public function error(string $m) : void{ $this->log[] = "error: $m"; }

	public function has(string $needle) : bool{
		foreach($this->log as $l){
			if(str_contains($l, $needle)){
				return true;
			}
		}
		return false;
	}
}

final class FakePlugin implements Plugin{

	public RecLogger $logger;
	public TaskScheduler $scheduler;

	public function __construct(private string $dir, private string $name = "FakePlugin"){
		$this->logger = new RecLogger();
		$this->scheduler = new TaskScheduler();
	}

	public function isEnabled() : bool{ return true; }

	public function getName() : string{ return $this->name; }

	public function getDataFolder() : string{ return $this->dir; }

	public function getLogger() : mixed{ return $this->logger; }

	public function getScheduler() : TaskScheduler{ return $this->scheduler; }
}
