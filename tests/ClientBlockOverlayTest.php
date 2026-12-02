<?php

declare(strict_types=1);

namespace kim\present\clientblockutils\tests;

use InvalidArgumentException;
use kim\present\clientblockutils\ClientBlockLayer;
use kim\present\clientblockutils\ClientBlockOverlay;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\player\Player;
use pocketmine\world\World;
use PHPUnit\Framework\TestCase;

final class ClientBlockOverlayTest extends TestCase{
    /** @var list<ClientboundPacket> packets sent to the player */
    private array $sent = [];
    /** @var list<ClientboundPacket> packets broadcast to the chunk viewers */
    private array $broadcast = [];
    /** @var list<array{int, int}> chunks the overlay listens on */
    private array $listening = [];

    private function world() : World{
        $world = self::createStub(World::class);
        $world->method("isLoaded")->willReturn(true);
        $world->method("createBlockUpdatePackets")->willReturnCallback(
            fn(array $blocks) : array => array_map(static fn(Vector3 $v) : UpdateBlockPacket => UpdateBlockPacket::create(
                BlockPosition::fromVector3($v), 1, UpdateBlockPacket::FLAG_NETWORK, UpdateBlockPacket::DATA_LAYER_NORMAL
            ), array_values($blocks))
        );
        $world->method("broadcastPacketToViewers")->willReturnCallback(function(Vector3 $pos, ClientboundPacket $packet) : void{
            $this->broadcast[] = $packet;
        });
        $world->method("registerChunkListener")->willReturnCallback(function(mixed $listener, int $x, int $z) : void{
            $this->listening[] = [$x, $z];
        });
        $world->method("unregisterChunkListener")->willReturnCallback(function(mixed $listener, int $x, int $z) : void{
            $this->listening = array_values(array_filter($this->listening, static fn(array $c) : bool => $c !== [$x, $z]));
        });
        return $world;
    }

    private function player(World &$world) : Player{
        $session = self::createStub(NetworkSession::class);
        $session->method("sendDataPacket")->willReturnCallback(function(ClientboundPacket $packet) : bool{
            $this->sent[] = $packet;
            return true;
        });
        $player = self::createStub(TestPlayer::class);
        $player->method("getWorld")->willReturnCallback(function() use (&$world) : World{
            return $world;
        });
        $player->method("isConnected")->willReturn(true);
        $player->method("getNetworkSession")->willReturn($session);
        return $player;
    }

    /** @return list<int> data layers of the UpdateBlockPackets sent to the player, sorted */
    private function sentLayers() : array{
        $layers = [];
        foreach($this->sent as $packet){
            if($packet instanceof UpdateBlockPacket){
                $layers[] = $packet->dataLayerId;
            }
        }
        sort($layers);
        return $layers;
    }

    public function testSetSendsToPlayer() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, $this->player($world));
        $overlay->set(new Vector3(1.5, 2, -3.2), VanillaBlocks::STONE());

        self::assertCount(1, $this->sent);
        $packet = $this->sent[0];
        self::assertInstanceOf(UpdateBlockPacket::class, $packet);
        self::assertSame(UpdateBlockPacket::DATA_LAYER_NORMAL, $packet->dataLayerId);
        self::assertSame([1, 2, -4], [$packet->blockPosition->getX(), $packet->blockPosition->getY(), $packet->blockPosition->getZ()]);
        self::assertSame([[0, -1]], $this->listening);
        self::assertSame([], $this->broadcast);
    }

    public function testWorldOverlayBroadcasts() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, null);
        $overlay->set(new Vector3(1, 2, 3), VanillaBlocks::LIGHT(), ClientBlockLayer::LIQUID);
        self::assertCount(1, $this->broadcast);
        self::assertSame([], $this->sent);
    }

    public function testRemoveRestoresEachLayer() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, $this->player($world));
        $pos = new Vector3(1, 2, 3);
        $overlay->set($pos, VanillaBlocks::LIGHT())->set($pos, VanillaBlocks::WATER(), ClientBlockLayer::LIQUID);
        $this->sent = [];

        $overlay->remove($pos);
        self::assertSame([0, 1], $this->sentLayers(), "the real block on the normal layer and air on the liquid layer");
        self::assertTrue($overlay->isEmpty());
        self::assertSame([], $this->listening);
    }

    public function testRemoveOneLayerKeepsTheOther() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, $this->player($world));
        $pos = new Vector3(1, 2, 3);
        $overlay->set($pos, VanillaBlocks::LIGHT())->set($pos, VanillaBlocks::WATER(), ClientBlockLayer::LIQUID);
        $overlay->remove($pos, ClientBlockLayer::LIQUID);
        self::assertNull($overlay->get($pos, ClientBlockLayer::LIQUID));
        self::assertNotNull($overlay->get($pos));
        self::assertFalse($overlay->isEmpty());
    }

    public function testNothingIsSentInAnotherWorld() : void{
        $world = $this->world();
        $player = $this->player($world);
        $overlay = new ClientBlockOverlay($this->world(), $player);
        $overlay->set(new Vector3(1, 2, 3), VanillaBlocks::STONE());
        self::assertSame([], $this->sent);
        self::assertCount(1, $overlay->getPositions());
    }

    public function testResendChunkSendsOnlyThatChunk() : void{
        $world = $this->world();
        $player = $this->player($world);
        $overlay = new ClientBlockOverlay($world, $player);
        $overlay->set(new Vector3(1, 2, 3), VanillaBlocks::STONE(), tileNbt: new CompoundTag());
        $overlay->set(new Vector3(40, 2, 3), VanillaBlocks::STONE());
        $this->sent = [];

        $overlay->resendChunk($player, 0, 0);
        self::assertCount(2, $this->sent);
        self::assertInstanceOf(UpdateBlockPacket::class, $this->sent[0]);
        self::assertInstanceOf(BlockActorDataPacket::class, $this->sent[1]);
    }

    public function testResendChunkIgnoresOtherPlayers() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, $this->player($world));
        $overlay->set(new Vector3(1, 2, 3), VanillaBlocks::STONE());
        $this->sent = [];
        $overlay->resendChunk($this->player($world), 0, 0);
        self::assertSame([], $this->sent);
    }

    public function testTileDataOnLiquidLayerIsRejected() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, null);
        $this->expectException(InvalidArgumentException::class);
        $overlay->set(new Vector3(1, 2, 3), VanillaBlocks::STONE(), ClientBlockLayer::LIQUID, new CompoundTag());
    }

    public function testDiscardSendsNothing() : void{
        $world = $this->world();
        $overlay = new ClientBlockOverlay($world, $this->player($world));
        $overlay->set(new Vector3(1, 2, 3), VanillaBlocks::STONE());
        $this->sent = [];
        $overlay->discard();
        self::assertSame([], $this->sent);
        self::assertTrue($overlay->isEmpty());
        self::assertSame([], $this->listening);
    }
}
