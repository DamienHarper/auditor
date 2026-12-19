<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;

/**
 * A proof, given by an authority outside the application, that a checkpoint existed at a date.
 *
 * It is stored beside the checkpoint, outside its signed payload: a checkpoint can be timestamped after it was signed,
 * several times, by several authorities. The type tells how to read the token, so that other kinds of proofs can be
 * stored the same way.
 */
final readonly class Timestamp
{
    /**
     * An RFC 3161 time-stamp token (a CMS SignedData of a TSTInfo), DER encoded.
     */
    public const string RFC3161 = 'rfc3161';

    /**
     * A timestamp of the stored checkpoint that cannot be read (the column was changed): its token is the JSON as it
     * was read, and the verification reports it as invalid.
     */
    public const string UNREADABLE = 'unreadable';

    /**
     * @param string $type      kind of proof (self::RFC3161)
     * @param string $authority name of the authority that gave it (its URL by default)
     * @param string $token     the proof, base64 encoded
     */
    public function __construct(
        public string $type,
        public string $authority,
        public string $token,
    ) {}

    /**
     * @return array{type: string, authority: string, token: string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'authority' => $this->authority, 'token' => $this->token];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidArgumentException when a key is missing
     */
    public static function fromArray(array $data): self
    {
        if (!\is_string($data['type'] ?? null) || !\is_string($data['authority'] ?? null) || !\is_string($data['token'] ?? null)) {
            throw new InvalidArgumentException('Unreadable checkpoint timestamp.');
        }

        return new self($data['type'], $data['authority'], $data['token']);
    }
}
