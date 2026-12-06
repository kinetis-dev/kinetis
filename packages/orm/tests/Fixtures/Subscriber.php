<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Entity;

/**
 * Value-object columns mapped through a converter, one of them nullable.
 * phpstan.neon and psalm.xml analyse this file, so both analyzers hold
 * #[Column] to accepting a Converter<Email> class.
 */
#[Entity(table: 'subscribers')]
final class Subscriber
{
    public int $id;

    #[Column(converter: EmailConverter::class)]
    public Email $email;

    #[Column(name: 'backup', converter: EmailConverter::class)]
    public ?Email $backupEmail = null;

    public function __construct(int $id, Email $email)
    {
        $this->id = $id;
        $this->email = $email;
    }
}
