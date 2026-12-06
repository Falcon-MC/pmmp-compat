<?php

declare(strict_types=1);

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php -d phar.readonly=0 scripts/patch-easyedit.php <original.phar> <patched.phar>\n");
    exit(1);
}

$source = realpath($argv[1]);
$output = $argv[2];
$expectedHash = '40f44573aa2cc42f87b1947a766fa9e7df8ea240109e4f280ba9e5b8277899ff';
if ($source === false || !is_file($source) || hash_file('sha256', $source) !== $expectedHash) {
    fwrite(STDERR, "Expected the original EasyEdit 3.1.0 PHAR from Poggit.\n");
    exit(1);
}
if (!str_ends_with($output, '.phar') || !is_dir(dirname($output)) || file_exists($output) || is_link($output)) {
    fwrite(STDERR, "Choose a new .phar path in an existing directory.\n");
    exit(1);
}
if (ini_get('phar.readonly')) {
    fwrite(STDERR, "Run PHP with -d phar.readonly=0.\n");
    exit(1);
}

function replaceEasyEditCode(Phar $phar, string $file, string $from, string $to): void {
    $entry = 'src/platz1de/EasyEdit/' . $file;
    $code = str_replace($from, $to, $phar[$entry]->getContent(), $replacements);
    if ($replacements !== 1) {
        throw new RuntimeException("Could not identify the expected code in $file");
    }
    $phar[$entry] = $code;
}

$temporary = dirname($output) . '/.easyedit-' . bin2hex(random_bytes(8)) . '.phar';
$status = 0;
try {
    if (!copy($source, $temporary)) {
        throw new RuntimeException('Could not copy the original archive');
    }
    $phar = new Phar($temporary);
    $phar->startBuffering();

    // The resource reply already returns to the server thread with the resolved block-tag tables.
    // Send the final filter back as IDs before the editor starts processing queued tasks.
    replaceEasyEditCode($phar, 'world/HeightMapCache.php',
        'private static array $ignore;', 'private static ?array $ignore = null;');
    replaceEasyEditCode($phar, 'world/HeightMapCache.php', <<<'PHP'
self::$ignore = [];
		try {
			foreach ($ignore as $block) {
				try {
					$tag = BlockTagManager::getTag($block, true);
					if ($tag instanceof BlockGroup) {
						throw new UnexpectedValueException("Masked block groups are not supported for terrain-ignored-blocks");
					}
					self::$ignore = array_merge(self::$ignore, $tag->getIds());
				} catch (UnsupportedBlockStateException) {
					self::$ignore[] = BlockParser::getRuntime($block) >> Block::INTERNAL_STATE_DATA_BITS;
				}
			}
		} catch (UnsupportedBlockStateException) {
			EasyEdit::getInstance()->getLogger()->error("Failed to load terrain-ignored-blocks, ignoring only air");
			self::$ignore = [BlockTypeIds::AIR];
		}
PHP, <<<'PHP'
$ids = [Block::EMPTY_STATE_ID];
		foreach ($ignore as $block) {
			try {
				$tag = BlockTagManager::getTag($block, true);
				if ($tag instanceof BlockGroup) {
					throw new UnexpectedValueException("Masked block groups are not supported for terrain-ignored-blocks");
				}
				$ids = array_merge($ids, $tag->getIds());
			} catch (UnsupportedBlockStateException) {
				try {
					$ids[] = BlockParser::getRuntime($block) >> Block::INTERNAL_STATE_DATA_BITS;
				} catch (UnsupportedBlockStateException | \pocketmine\data\bedrock\block\BlockStateDeserializeException) {
					EasyEdit::getInstance()->getLogger()->warning("Unknown terrain-ignored-blocks entry: " . $block);
				}
			}
		}
		self::setIgnore(array_values(array_unique($ids)));
PHP);
    replaceEasyEditCode($phar, 'world/HeightMapCache.php', <<<'PHP'
return self::$ignore;
	}
PHP, <<<'PHP'
return self::$ignore ?? [Block::EMPTY_STATE_ID];
	}

	/** @param int[] $ids */
	public static function setIgnore(array $ids): void
	{
		self::$ignore = $ids;
		self::prepare();
	}

	public static function awaitIgnore(): void
	{
		$thread = \platz1de\EasyEdit\thread\EditThread::getInstance();
		while (self::$ignore === null) {
			$thread->checkExecution();
			$thread->waitForData();
		}
	}
PHP);
    replaceEasyEditCode($phar, 'utils/ConfigManager.php',
        'HeightMapCache::loadIgnore(self::$terrainIgnored);', 'HeightMapCache::awaitIgnore();');
    replaceEasyEditCode($phar, 'thread/output/ResourceData.php', <<<'PHP'
BlockStateConvertor::loadResourceData($stream->getString(), $stream->getString());
		BedrockStatePreprocessor::loadResourceData($stream->getString());
		BlockTagManager::loadResourceData($stream->getString());
		TileConvertor::load($stream->getLong());
		HeightMapCache::loadIgnore(ConfigManager::getTerrainIgnored());
PHP, <<<'PHP'
try {
			BlockStateConvertor::loadResourceData($stream->getString(), $stream->getString());
			BedrockStatePreprocessor::loadResourceData($stream->getString());
			BlockTagManager::loadResourceData($stream->getString());
			TileConvertor::load($stream->getLong());
			HeightMapCache::loadIgnore(ConfigManager::getTerrainIgnored());
		} finally {
			\platz1de\EasyEdit\thread\input\TerrainIgnoreInputData::sendIds(HeightMapCache::getIgnore());
		}
PHP);
    $phar['src/platz1de/EasyEdit/thread/input/TerrainIgnoreInputData.php'] = <<<'PHP'
<?php

namespace platz1de\EasyEdit\thread\input;

use platz1de\EasyEdit\utils\ExtendedBinaryStream;
use platz1de\EasyEdit\world\HeightMapCache;

final class TerrainIgnoreInputData extends InputData
{
	/** @var int[] */
	private array $ids = [];

	/** @param int[] $ids */
	public static function sendIds(array $ids): void
	{
		$data = new self();
		$data->ids = $ids;
		$data->send();
	}

	public function putData(ExtendedBinaryStream $stream): void
	{
		$stream->putInt(count($this->ids));
		foreach ($this->ids as $id) {
			$stream->putLong($id);
		}
	}

	public function parseData(ExtendedBinaryStream $stream): void
	{
		$count = $stream->getInt();
		for ($index = 0; $index < $count; ++$index) {
			$this->ids[] = $stream->getLong();
		}
	}

	public function handle(): void
	{
		HeightMapCache::setIgnore($this->ids);
	}
}
PHP;

    replaceEasyEditCode($phar, 'environment/MainThreadHandler.php', <<<'PHP'
$c = clone $c;
			foreach ($c->getTiles() as $tile) {
				$c->removeTile($tile);
			}
PHP, <<<'PHP'
$c = \pmmpcompat\world\ChunkEdit::snapshot($chunk->getWorld(), $x, $z);
PHP);
    replaceEasyEditCode($phar, 'environment/MainThreadHandler.php',
        'return new InjectingSubChunkController($manager);', 'return new ChunkController($manager);');
    replaceEasyEditCode($phar, 'thread/chunk/ChunkRequestExecutor.php', <<<'PHP'
ChunkInformation::fromChunk(LoaderManager::getChunk($world, $x, $z))->putData($stream);
PHP, <<<'PHP'
$source = LoaderManager::getChunk($world, $x, $z);
		$tiles = array_map(static fn(\pocketmine\block\tile\Tile $tile) => $tile->saveNBT(), $source->getTiles());
		(new ChunkInformation(\pmmpcompat\world\ChunkEdit::snapshot($world, $x, $z), $tiles))->putData($stream);
PHP);

    // Falcon sends the actual changed blocks. The edited snapshot must not replace a whole live chunk.
    replaceEasyEditCode($phar, 'utils/LoaderManager.php', <<<'PHP'
$preparedInjections = [];
		foreach ($injections as $hash => $injection) {
			World::getBlockXYZ($hash, $x, $y, $z);
			$preparedInjections[$x][$z][$y] = $injection;
		}

		foreach ($chunks as $hash => $chunk) {
			World::getXZ($hash, $x, $z);
			self::injectChunk($world, $x, $z, $chunk, $preparedInjections[$x][$z] ?? []);
			$world->unloadChunk($x, $z);
		}
PHP, <<<'PHP'
\pmmpcompat\world\ChunkEdit::apply($world, array_map(static fn(ChunkInformation $chunk) => $chunk->getChunk(), $chunks));
PHP);
    $phar->stopBuffering();
    unset($phar);
    if (!link($temporary, $output)) {
        throw new RuntimeException('Could not create the patched archive at the requested path');
    }
    fwrite(STDOUT, "Created $output\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    if (is_file($temporary)) {
        unlink($temporary);
    }
}
exit($status);
