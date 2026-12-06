<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests\Fixtures;

use LogicException;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/** An upload whose transport reported no size, which PSR-7 permits. */
final class UnsizedUploadedFile implements UploadedFileInterface
{
    #[\Override]
    public function getStream(): StreamInterface
    {
        throw new LogicException('Not read by the size rule.');
    }

    #[\Override]
    public function moveTo(string $targetPath): void
    {
        throw new LogicException('Not moved.');
    }

    #[\Override]
    public function getSize(): ?int
    {
        return null;
    }

    #[\Override]
    public function getError(): int
    {
        return UPLOAD_ERR_OK;
    }

    #[\Override]
    public function getClientFilename(): ?string
    {
        return null;
    }

    #[\Override]
    public function getClientMediaType(): ?string
    {
        return null;
    }
}
