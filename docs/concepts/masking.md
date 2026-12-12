---
description: "Record that a sensitive field changed without storing its values: #[Mask] with the Hidden or KeyedHash strategy, the mask secret, and what masking does not cover."
---

# Masking sensitive fields

Some fields must not be copied into the audit tables: a national id, a phone number, a token. `#[Ignore]` leaves
the field out of the history altogether; `#[Mask]` keeps the **fact** that it changed, and stores a placeholder or a
keyed hash instead of its values.

## 🎭 Declaring a mask

`#[Mask]` goes on the property, or on the class with `field:` (for an Eloquent model, whose attributes are not
properties). It is repeatable on the class.

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Masking\MaskStrategy;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[Auditable]
class Customer
{
    #[ORM\Column]
    #[Mask(strategy: MaskStrategy::KeyedHash)]
    private string $email = '';

    #[ORM\Column(nullable: true)]
    #[Mask]
    private ?string $pin = null;
}
```

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Masking\MaskStrategy;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Mask(field: 'email', strategy: MaskStrategy::KeyedHash)]
#[Mask(field: 'pin')]
class Customer extends Model {}
```

The Eloquent provider also takes masks from its configuration, without attributes (the `masks` option of a model:
`'masks' => ['email' => 'keyed_hash']`), merged field by field with the attributes.

## 🔐 Strategies

| Strategy | Stored as `old` / `new` | Use it to |
|---|---|---|
| `MaskStrategy::Hidden` (default) | `"***"` | Show that the field changed, nothing more |
| `MaskStrategy::KeyedHash` | HMAC-SHA256 of the value, keyed with the mask secret | Find the entries of one value without storing it: equal values give equal hashes |

A `null` value stays `null`, so a field that gets a value or loses it still reads as such. A string is hashed as
is, any other value as its JSON encoding.

To find the entries recorded for a value, hash it with the same secret:

```php
use DH\Auditor\Masking\Masker;
use DH\Auditor\Masking\MaskStrategy;

$hash = new Masker($secret)->mask(MaskStrategy::KeyedHash, 'ada@example.com');
// then filter the entries whose diffs hold $hash, with the JSON filters of the provider
```

## 🗝️ The mask secret

`MaskStrategy::KeyedHash` needs the `mask_secret` option of the provider (at least 32 bytes with Doctrine). Keep it
out of the code (an environment variable) and out of the audit database. Without it, a class with a keyed hash mask
fails when its attributes are loaded, before anything is written.

Changing the secret changes the hashes recorded from then on: older entries no longer match the new ones.

| Package | Option |
|---|---|
| auditor-doctrine-provider | `mask_secret` of the provider `Configuration` |
| auditor-bundle | `dh_auditor.providers.doctrine.mask_secret` |
| auditor-eloquent-provider | `mask_secret` of the provider `Configuration` |
| auditor-laravel | `mask_secret` of `config/auditor.php` (`AUDITOR_MASK_SECRET`) |

## ⚠️ What a mask does not cover

- **Identifiers and relations**: the identifier is written in clear in `object_id`, and a many-to-many relation is
  recorded by `associate` / `dissociate` entries, which hold no field values. With Doctrine, a `#[Mask]` on an
  identifier or a collection fails when the attributes are loaded.
- **The label of the object** (its `__toString()`, or the `entity_label_resolver`) is written in clear in the
  `source` of every entry: keep masked values out of it.
- A masked field gets no `#[DiffLabel]` label, and a masked JSON field no deep diff.
- Masks apply to the entries written from then on: entries recorded before the mask keep their values. Clean them
  with the retention tools of the provider if they must go.

## Related

- [Audit entries](entries.md): the diffs envelope
- [API reference](../api/index.md#mask): the `Mask` attribute and the `Masker`
