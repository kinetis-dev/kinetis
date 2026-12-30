<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\Denormalizer\WebauthnSerializerFactory;

/**
 * The library's serializer, admitting only the `none` attestation format.
 * Shared by the ceremonies and the SQL store, which writes credential
 * records through it.
 *
 * @internal
 */
final class WebauthnSerializer
{
    public static function attestationSupport(): AttestationStatementSupportManager
    {
        return new AttestationStatementSupportManager([new NoneAttestationStatementSupport()]);
    }

    public static function create(): SerializerInterface
    {
        return new WebauthnSerializerFactory(self::attestationSupport())->create();
    }
}
