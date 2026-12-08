<?php
/**
 * Element id minting (01 §2), ported from V3 Abilities src/Tree/IdMinter.php.
 *
 * Ids are 7 lowercase hex digits drawn from random_int( 0, 0xfffffff ) (the
 * editor's own ids have this form; Elementor's PHP Utils::generate_random_string()
 * is dechex( rand() ), Elementor 4.3.5 includes/utils.php:394, which is neither
 * fixed-length nor a CSPRNG, so the engine never uses it). Every id of the
 * document and every id minted is reserved: a minted id is unique in the document.
 * Repeater row minting of the original is dropped: the engine keeps rows as sent.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Ported
 */

namespace WPOS\ElementorEngine\Driver\V3\Ported;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\EngineError;

final class IdMinter
{
    /** Largest drawn value: 7 hex digits. */
    private const MAX = 0xfffffff;

    /** Draws before giving up (a broken injected source would loop forever). */
    private const ATTEMPTS = 10000;

    /** @var callable(int,int):int */
    private $randomInt;

    /** @var array<string,true> 'i' . id => true, so numeric ids stay strings */
    private array $reserved = [];

    /**
     * @param callable(int,int):int|null $randomInt id source; PHP's CSPRNG random_int by default
     * @param iterable<string> $taken ids already in use
     */
    public function __construct(?callable $randomInt = null, iterable $taken = [])
    {
        $this->randomInt = $randomInt ?? 'random_int';
        foreach ($taken as $id) {
            $this->reserve((string) $id);
        }
    }

    public function reserve(string ...$ids): void
    {
        foreach ($ids as $id) {
            $this->reserved['i' . $id] = true;
        }
    }

    public function isReserved(string $id): bool
    {
        return isset($this->reserved['i' . $id]);
    }

    /**
     * A new id, not reserved; it is reserved at once.
     *
     * @throws EngineError el_internal when the source keeps returning reserved ids
     */
    public function next(): string
    {
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $id = sprintf('%07x', (int) call_user_func($this->randomInt, 0, self::MAX));
            if (!isset($this->reserved['i' . $id])) {
                $this->reserved['i' . $id] = true;
                return $id;
            }
        }
        throw EngineError::make('el_internal', ['reason' => 'id source returned only reserved ids']);
    }
}
