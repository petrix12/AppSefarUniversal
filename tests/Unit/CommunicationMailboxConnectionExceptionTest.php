<?php

namespace Tests\Unit;

use App\Exceptions\CommunicationMailboxConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommunicationMailboxConnectionExceptionTest extends TestCase
{
    #[DataProvider('providerErrors')]
    public function test_provider_errors_produce_safe_actionable_reasons(array $errors, string $reason, string $expected): void
    {
        $exception = CommunicationMailboxConnectionException::fromImapErrors($errors);

        $this->assertSame($reason, $exception->reason);
        $this->assertStringContainsString($expected, $exception->getMessage());
        $this->assertStringNotContainsString('private-provider-secret', $exception->getMessage());
    }

    public static function providerErrors(): array
    {
        return [
            'google authentication' => [['[AUTHENTICATIONFAILED] Invalid credentials private-provider-secret'], 'authentication', 'rechazó el acceso'],
            'application password required' => [['[ALERT] Application-specific password required private-provider-secret'], 'authentication', 'contraseña de aplicación'],
            'certificate error' => [['Certificate failure: private-provider-secret', 'Can not authenticate to IMAP server'], 'tls', 'conexión segura'],
            'untrusted CA' => [['Certificate failure for imap.gmail.com: unable to get local issuer certificate private-provider-secret'], 'cert_untrusted', 'cadena de confianza'],
            'self signed' => [['Certificate failure: self-signed certificate in certificate chain private-provider-secret'], 'cert_self_signed', 'autofirmado'],
            'hostname mismatch' => [['Certificate failure: hostname mismatch private-provider-secret'], 'cert_hostname', 'no coincide'],
            'expired' => [['Certificate failure: certificate has expired private-provider-secret'], 'cert_expired', 'caducado'],
            'not yet valid' => [['Certificate failure: certificate is not yet valid private-provider-secret'], 'cert_not_yet_valid', 'todavía no es válido'],
            'revoked' => [['Certificate failure: certificate revoked private-provider-secret'], 'cert_revoked', 'revocado'],
            'unsupported TLS' => [['TLS failure: unsupported protocol private-provider-secret'], 'tls_protocol', 'protocolo TLS compatible'],
            'SSL negotiation' => [['SSL negotiation failed private-provider-secret'], 'tls', 'conexión segura'],
            'imap disabled' => [['Your account is not enabled for IMAP use private-provider-secret'], 'imap_disabled', 'IMAP no está habilitado'],
            'connection limit' => [['Too many simultaneous connections private-provider-secret'], 'connection_limit', 'límite de conexiones IMAP'],
            'dns failure' => [['getaddrinfo: Name or service not known private-provider-secret'], 'dns', 'resolución DNS'],
            'network failure' => [["Can't connect to imap.example.test: Connection refused private-provider-secret"], 'network', 'conectarse al servidor IMAP'],
            'folder unavailable' => [['[NONEXISTENT] No such mailbox private-provider-secret'], 'folder', 'carpeta indicada'],
            'unknown response' => [['Unexpected response: private-provider-secret'], 'unknown', 'no se identificó la causa'],
            'empty response' => [[], 'unknown', 'no se identificó la causa'],
        ];
    }

    public function test_unrecognized_reason_cannot_be_used_to_display_private_details(): void
    {
        $exception = new CommunicationMailboxConnectionException('private-provider-secret');

        $this->assertSame('unknown', $exception->reason);
        $this->assertStringNotContainsString('private-provider-secret', $exception->getMessage());
    }
}
