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

use Closure;
use pocketmine\block\Block;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\World;
use WeakMap;

/**
 * Entry point of the library. Call {@see register()} once from your plugin's onEnable(), then create overlays with
 * {@see forPlayer()} or {@see forWorld()}.
 *
 * Overlays also work without {@see register()}, but then nothing paints them again: a chunk resend or a change of the
 * real block makes them disappear until they are set again.
 */
final class ClientBlocks{
    private static ?PluginBase $plugin = null;

    /** @var WeakMap<Player, array<int, ClientBlockOverlay>>|null spl_object_id(overlay) => overlay, only overlays with blocks */
    private static ?WeakMap $playerOverlays = null;

    private function __construct(){
        // NOOP
    }

    /**
     * Registers the listener that paints the overlays again on chunk resends and drops the overlays of players who
     * quit. Idempotent: calls after the first are ignored while the plugin that registered first is enabled.
     */
    public static function register(PluginBase $plugin) : void{
        if(self::isRegistered()){
            return;
        }
        self::$plugin = $plugin;
        $plugin->getServer()->getPluginManager()->registerEvents(new ClientBlockListener(), $plugin);
    }

    public static function isRegistered() : bool{
        return self::$plugin !== null && self::$plugin->isEnabled();
    }

    /**
     * Creates an overlay only the given player sees, in the given world (default: the world the player is in now).
     * While the player is in another world nothing is sent; the blocks show up again when the player comes back.
     */
    public static function forPlayer(Player $player, ?World $world = null) : ClientBlockOverlay{
        return new ClientBlockOverlay($world ?? $player->getWorld(), $player);
    }

    /** Creates an overlay every player who sees the chunk sees, including players who come into view later. */
    public static function forWorld(World $world) : ClientBlockOverlay{
        return new ClientBlockOverlay($world, null);
    }

    /** Returns the network block ID of the given block, as UpdateBlockPacket expects it. */
    public static function networkId(Block $block) : int{
        return TypeConverter::getInstance()->getBlockTranslator()->internalIdToNetworkId($block->getStateId());
    }

    /**
     * Runs $closure on the next tick, after the world has sent its own block updates of this tick.
     * Does nothing unless {@see register()} was called.
     *
     * @param Closure() : void $closure
     *
     * @internal
     */
    public static function nextTick(Closure $closure) : void{
        if(self::$plugin !== null && self::$plugin->isEnabled()){
            self::$plugin->getScheduler()->scheduleDelayedTask(new ClosureTask($closure), 1);
        }
    }

    /** @internal */
    public static function track(Player $player, ClientBlockOverlay $overlay) : void{
        self::$playerOverlays ??= new WeakMap();
        $overlays = self::$playerOverlays[$player] ?? [];
        $overlays[spl_object_id($overlay)] = $overlay;
        self::$playerOverlays[$player] = $overlays;
    }

    /** @internal */
    public static function untrack(Player $player, ClientBlockOverlay $overlay) : void{
        if(self::$playerOverlays === null || !isset(self::$playerOverlays[$player])){
            return;
        }
        $overlays = self::$playerOverlays[$player];
        unset($overlays[spl_object_id($overlay)]);
        if($overlays === []){
            unset(self::$playerOverlays[$player]);
        }else{
            self::$playerOverlays[$player] = $overlays;
        }
    }

    /**
     * Drops every overlay of the player without sending packets.
     *
     * @internal
     */
    public static function discardAll(Player $player) : void{
        if(self::$playerOverlays === null || !isset(self::$playerOverlays[$player])){
            return;
        }
        foreach(self::$playerOverlays[$player] as $overlay){
            $overlay->discard();
        }
        unset(self::$playerOverlays[$player]);
    }
}
