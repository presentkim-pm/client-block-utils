<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\clientblockutils;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerPostChunkSendEvent;
use pocketmine\event\player\PlayerQuitEvent;

/** @internal */
final class ClientBlockListener implements Listener{

    /**
     * The chunk the client just received has the real blocks only: paint the overlays of that chunk again.
     *
     * @priority MONITOR
     */
    public function onPlayerPostChunkSend(PlayerPostChunkSendEvent $event) : void{
        $player = $event->getPlayer();
        $chunkX = $event->getChunkX();
        $chunkZ = $event->getChunkZ();
        foreach($player->getWorld()->getChunkListeners($chunkX, $chunkZ) as $listener){
            if($listener instanceof ClientBlockOverlay){
                $listener->resendChunk($player, $chunkX, $chunkZ);
            }
        }
    }

    /** @priority MONITOR */
    public function onPlayerQuit(PlayerQuitEvent $event) : void{
        ClientBlocks::discardAll($event->getPlayer());
    }
}
