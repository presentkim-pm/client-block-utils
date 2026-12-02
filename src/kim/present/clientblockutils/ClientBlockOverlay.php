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

use InvalidArgumentException;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\player\Player;
use pocketmine\world\ChunkListener;
use pocketmine\world\ChunkListenerNoOpTrait;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

/**
 * Blocks that only exist on clients: the world keeps its real blocks, the viewers see these instead.
 *
 * The overlay paints its blocks again whenever they would get lost: when a viewer receives the chunk again (moving
 * back into view, rejoining the world) and when the real block at a position changes. Removing a block sends the real
 * one back. Create one with {@see ClientBlocks::forPlayer()} or {@see ClientBlocks::forWorld()}.
 *
 * Two overlays on the same position overwrite each other on the client: the one that sent last is shown.
 */
final class ClientBlockOverlay implements ChunkListener{
    use ChunkListenerNoOpTrait;

    /** @var array<string, ClientBlockEntry> "x:y:z" => entry */
    private array $entries = [];

    /** @var array<string, int> "chunkX:chunkZ" => number of entries in the chunk */
    private array $chunks = [];

    /** @var array<string, true> "x:y:z" => entries to send again on the next tick */
    private array $dirty = [];

    /**
     * @param Player|null $player the only viewer, or null for every player who sees the chunk
     *
     * @internal use {@see ClientBlocks::forPlayer()} or {@see ClientBlocks::forWorld()}
     */
    public function __construct(
        private readonly World $world,
        private readonly ?Player $player
    ){}

    public function getWorld() : World{
        return $this->world;
    }

    /** Returns the only viewer, or null when every player who sees the chunk sees the blocks. */
    public function getPlayer() : ?Player{
        return $this->player;
    }

    /**
     * Shows $block at the position on the given layer.
     *
     * @param CompoundTag|null $tileNbt block entity data sent along (a structure block's bounding box, for example),
     *                                  only for the normal layer
     *
     * @throws InvalidArgumentException if tile data is given for the liquid layer
     */
    public function set(Vector3 $pos, Block $block, ClientBlockLayer $layer = ClientBlockLayer::NORMAL, ?CompoundTag $tileNbt = null) : self{
        if($tileNbt !== null && $layer !== ClientBlockLayer::NORMAL){
            throw new InvalidArgumentException("Tile data can only be sent with a block on the normal layer");
        }
        $x = $pos->getFloorX();
        $y = $pos->getFloorY();
        $z = $pos->getFloorZ();
        $key = self::blockKey($x, $y, $z);
        $entry = $this->entries[$key] ?? null;
        if($entry === null){
            if($this->entries === [] && $this->player !== null){
                ClientBlocks::track($this->player, $this);
            }
            $entry = $this->entries[$key] = new ClientBlockEntry($x, $y, $z);
            $this->addChunkEntry($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
        }
        $entry->blocks[$layer->value] = $block;
        if($layer === ClientBlockLayer::NORMAL){
            $entry->tileNbt = $tileNbt;
        }

        $packets = [self::createPacket($entry->position(), $block, $layer)];
        if($tileNbt !== null){
            $packets[] = BlockActorDataPacket::create($entry->position(), new CacheableNbt($tileNbt));
        }
        $this->send($entry, $packets);
        return $this;
    }

    /** Returns the block shown at the position on the given layer, or null if there is none. */
    public function get(Vector3 $pos, ClientBlockLayer $layer = ClientBlockLayer::NORMAL) : ?Block{
        return ($this->entries[self::blockKey($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())] ?? null)?->blocks[$layer->value] ?? null;
    }

    /**
     * Removes the block at the position and shows the real one again.
     *
     * @param ClientBlockLayer|null $layer the layer to remove, or null for both
     */
    public function remove(Vector3 $pos, ?ClientBlockLayer $layer = null) : self{
        $key = self::blockKey($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
        $entry = $this->entries[$key] ?? null;
        if($entry === null){
            return $this;
        }

        $layers = $layer === null ? [ClientBlockLayer::LIQUID, ClientBlockLayer::NORMAL] : [$layer];
        $packets = [];
        foreach($layers as $removed){
            if(isset($entry->blocks[$removed->value])){
                unset($entry->blocks[$removed->value]);
                $packets = [...$packets, ...$this->createRestorePackets($entry, $removed)];
            }
        }
        if($entry->blocks === []){
            $this->removeEntry($key, $entry);
        }
        $this->send($entry, $packets);
        return $this;
    }

    /** Removes every block of the overlay and shows the real ones again. */
    public function clear() : void{
        foreach($this->entries as $entry){
            $this->remove(new Vector3($entry->x, $entry->y, $entry->z));
        }
    }

    /** Forgets every block without sending packets, for when the viewer is gone or already got the real blocks. */
    public function discard() : void{
        foreach($this->entries as $key => $entry){
            $this->removeEntry($key, $entry);
        }
        $this->dirty = [];
    }

    public function isEmpty() : bool{
        return $this->entries === [];
    }

    /**
     * Returns the positions of the blocks of the overlay.
     *
     * @return list<Vector3>
     */
    public function getPositions() : array{
        $positions = [];
        foreach($this->entries as $entry){
            $positions[] = new Vector3($entry->x, $entry->y, $entry->z);
        }
        return $positions;
    }

    /**
     * Sends the blocks of the chunk to a player who just received it.
     *
     * @internal
     */
    public function resendChunk(Player $player, int $chunkX, int $chunkZ) : void{
        if(($this->player !== null && $this->player !== $player) || $player->getWorld() !== $this->world){
            return;
        }
        $packets = [];
        foreach($this->entries as $entry){
            if($entry->x >> Chunk::COORD_BIT_SIZE === $chunkX && $entry->z >> Chunk::COORD_BIT_SIZE === $chunkZ){
                $packets = [...$packets, ...self::createEntryPackets($entry)];
            }
        }
        if($packets !== [] && $player->isConnected()){
            foreach($packets as $packet){
                $player->getNetworkSession()->sendDataPacket($packet);
            }
        }
    }

    /**
     * The real block changed, so the world sends it to the viewers at the end of this tick. Paint ours again after it.
     *
     * @internal
     */
    public function onBlockChanged(Vector3 $block) : void{
        $key = self::blockKey($block->getFloorX(), $block->getFloorY(), $block->getFloorZ());
        if(!isset($this->entries[$key]) || !ClientBlocks::isRegistered()){
            return;
        }
        if($this->dirty === []){
            ClientBlocks::nextTick(function() : void{
                $this->flushDirty();
            });
        }
        $this->dirty[$key] = true;
    }

    private function flushDirty() : void{
        $dirty = $this->dirty;
        $this->dirty = [];
        foreach($dirty as $key => $_){
            $entry = $this->entries[$key] ?? null;
            if($entry !== null){
                $this->send($entry, self::createEntryPackets($entry));
            }
        }
    }

    /** @param ClientboundPacket[] $packets */
    private function send(ClientBlockEntry $entry, array $packets) : void{
        if($packets === [] || !$this->world->isLoaded()){
            return;
        }
        if($this->player === null){
            // The world buffers packets by chunk and sends them in one batch at the end of the tick
            $pos = new Vector3($entry->x, $entry->y, $entry->z);
            foreach($packets as $packet){
                $this->world->broadcastPacketToViewers($pos, $packet);
            }
            return;
        }
        if(!$this->player->isConnected() || $this->player->getWorld() !== $this->world){
            return;
        }
        foreach($packets as $packet){
            $this->player->getNetworkSession()->sendDataPacket($packet);
        }
    }

    /** @return list<ClientboundPacket> */
    private static function createEntryPackets(ClientBlockEntry $entry) : array{
        $packets = [];
        foreach($entry->blocks as $layer => $block){
            $packets[] = self::createPacket($entry->position(), $block, ClientBlockLayer::from($layer));
        }
        if($entry->tileNbt !== null && isset($entry->blocks[ClientBlockLayer::NORMAL->value])){
            $packets[] = BlockActorDataPacket::create($entry->position(), new CacheableNbt($entry->tileNbt));
        }
        return $packets;
    }

    /** @return list<ClientboundPacket> */
    private function createRestorePackets(ClientBlockEntry $entry, ClientBlockLayer $layer) : array{
        if($layer === ClientBlockLayer::LIQUID){
            // The server never uses the liquid layer: it is always empty on a client that only got real blocks
            return [self::createPacket($entry->position(), VanillaBlocks::AIR(), ClientBlockLayer::LIQUID)];
        }
        if(!$this->world->isLoaded()){
            return [];
        }
        return $this->world->createBlockUpdatePackets([new Vector3($entry->x, $entry->y, $entry->z)]);
    }

    private static function createPacket(BlockPosition $pos, Block $block, ClientBlockLayer $layer) : UpdateBlockPacket{
        return UpdateBlockPacket::create($pos, ClientBlocks::networkId($block), UpdateBlockPacket::FLAG_NETWORK, $layer->value);
    }

    /** Plain string keys instead of World::blockHash(): no native extension (ext-morton) dependency in tests */
    private static function blockKey(int $x, int $y, int $z) : string{
        return "$x:$y:$z";
    }

    private static function chunkKey(int $chunkX, int $chunkZ) : string{
        return "$chunkX:$chunkZ";
    }

    private function addChunkEntry(int $chunkX, int $chunkZ) : void{
        $chunkKey = self::chunkKey($chunkX, $chunkZ);
        if(!isset($this->chunks[$chunkKey])){
            $this->chunks[$chunkKey] = 0;
            $this->world->registerChunkListener($this, $chunkX, $chunkZ);
        }
        ++$this->chunks[$chunkKey];
    }

    private function removeEntry(string $key, ClientBlockEntry $entry) : void{
        unset($this->entries[$key], $this->dirty[$key]);
        $chunkX = $entry->x >> Chunk::COORD_BIT_SIZE;
        $chunkZ = $entry->z >> Chunk::COORD_BIT_SIZE;
        $chunkKey = self::chunkKey($chunkX, $chunkZ);
        if(isset($this->chunks[$chunkKey]) && --$this->chunks[$chunkKey] <= 0){
            unset($this->chunks[$chunkKey]);
            $this->world->unregisterChunkListener($this, $chunkX, $chunkZ);
        }
        if($this->entries === [] && $this->player !== null){
            ClientBlocks::untrack($this->player, $this);
        }
    }
}
