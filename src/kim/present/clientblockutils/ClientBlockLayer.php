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

use pocketmine\network\mcpe\protocol\UpdateBlockPacket;

/**
 * A data layer of a block on the client. Every block position has two: the normal layer holds the block itself, the
 * liquid layer holds a liquid inside it (a waterlogged block). The server only uses the normal layer, so the liquid
 * layer can show a client-only block (a light block, for example) without hiding the real one.
 */
enum ClientBlockLayer : int{
    case NORMAL = UpdateBlockPacket::DATA_LAYER_NORMAL;
    case LIQUID = UpdateBlockPacket::DATA_LAYER_LIQUID;
}
