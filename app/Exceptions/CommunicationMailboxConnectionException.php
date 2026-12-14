<?php

namespace App\Exceptions;

use RuntimeException;

class CommunicationMailboxConnectionException extends RuntimeException
{
    private const MESSAGES = [
        'missing_extension' => 'La extensión IMAP de PHP no está habilitada en el servidor de la aplicación. Pide al administrador del servidor que la habilite.',
        'missing_host' => 'Falta indicar el servidor IMAP del buzón de respuestas.',
        'missing_username' => 'Falta indicar el usuario del buzón de respuestas.',
        'missing_password' => 'Falta la contraseña de aplicación del buzón o no se puede descifrar. Introdúcela nuevamente.',
        'invalid_settings' => 'El servidor IMAP o la carpeta del buzón contienen caracteres no permitidos.',
        'dns' => 'El servidor de la aplicación no pudo encontrar el servidor IMAP. Revisa el nombre del servidor y la resolución DNS.',
        'cert_untrusted' => 'El servidor de la aplicación no pudo verificar la cadena de confianza del certificado IMAP. Pide al proveedor del alojamiento revisar y actualizar sus certificados raíz.',
        'cert_self_signed' => 'La conexión IMAP presentó un certificado autofirmado o una cadena autofirmada. Pide al proveedor del alojamiento revisar el certificado recibido y la conexión de red.',
        'cert_hostname' => 'El certificado recibido no coincide con el nombre del servidor IMAP. Revisa el servidor configurado y la conexión de red del alojamiento.',
        'cert_expired' => 'Un certificado recibido durante la conexión IMAP está caducado. Pide al proveedor del alojamiento revisar la cadena de certificados y el reloj del servidor.',
        'cert_not_yet_valid' => 'Un certificado recibido durante la conexión IMAP todavía no es válido. Pide al proveedor del alojamiento revisar la cadena de certificados y el reloj del servidor.',
        'cert_revoked' => 'Un certificado recibido durante la conexión IMAP figura como revocado. Pide al proveedor del alojamiento revisar la cadena de certificados.',
        'tls_protocol' => 'El servidor de la aplicación y el servidor IMAP no pudieron acordar un protocolo TLS compatible. Pide al proveedor del alojamiento revisar la versión y configuración de TLS.',
        'tls' => 'No se pudo establecer una conexión segura con el servidor IMAP. Revisa TLS y los certificados del servidor de la aplicación.',
        'imap_disabled' => 'El proveedor indica que IMAP no está habilitado para este buzón. Revisa la configuración de acceso IMAP de la organización.',
        'connection_limit' => 'El proveedor informó que se alcanzó el límite de conexiones IMAP. Cierra conexiones innecesarias o vuelve a intentarlo más tarde.',
        'authentication' => 'El servidor de correo rechazó el acceso. Revisa el usuario, la contraseña de aplicación y las restricciones de acceso IMAP de la organización.',
        'folder' => 'El servidor de correo no encontró la carpeta indicada o no permite acceder a ella. Revisa el nombre de la carpeta.',
        'network' => 'El servidor de la aplicación no pudo conectarse al servidor IMAP. Revisa la conectividad y el puerto SSL/TLS.',
        'unknown' => 'No se pudo conectar al buzón y no se identificó la causa. Revisa la conectividad IMAP del servidor y consulta al proveedor de correo.',
    ];

    public readonly string $reason;

    public function __construct(string $reason)
    {
        $this->reason = array_key_exists($reason, self::MESSAGES) ? $reason : 'unknown';

        parent::__construct(self::MESSAGES[$this->reason]);
    }

    public static function fromImapErrors(array $errors): self
    {
        // Provider responses can contain private information. Only retain a fixed reason code.
        $details = implode("\n", array_filter($errors, 'is_string'));

        $patterns = [
            'dns' => '/getaddrinfo|name or service not known|temporary failure in name resolution|could not resolve|failed to resolve|nodename nor servname|no such host|unknown host/i',
            'cert_self_signed' => '/self[ -]signed certificate/i',
            'cert_hostname' => '/hostname mismatch|host(?:name)? (?:does not|doesn.t) match|certificate (?:name |subject name )?(?:mismatch|does not match)|no alternative certificate subject name/i',
            'cert_expired' => '/certificate (?:has )?expired/i',
            'cert_not_yet_valid' => '/certificate (?:is )?not yet valid/i',
            'cert_revoked' => '/certificate (?:has been |is )?revoked/i',
            'cert_untrusted' => '/unable to (?:get|find) (?:local )?issuer certificate|unable to verify (?:the first certificate|local issuer)|certificate verify failed|certificate not trusted|unknown ca|invalid ca certificate/i',
            'tls_protocol' => '/wrong version number|unsupported protocol|protocol version|no protocols available|no shared cipher/i',
            'tls' => '/certificate|ssl (?:error|failure|negotiation)|tls (?:error|failure|negotiation)|handshake/i',
            'imap_disabled' => '/not enabled for imap|imap (?:access|use) (?:is )?(?:disabled|not enabled)|imap.*disabled/i',
            'connection_limit' => '/too many simultaneous connections|too many connections|connection limit/i',
            'authentication' => '/authenticationfailed|authorizationfailed|invalid credentials|authentication failed|login failed|login failure|login disabled|application.specific password|web login required|log in via your web browser|username and password not accepted/i',
            'folder' => '/\[nonexistent\]|no such mailbox|mailbox (?:does not exist|not found|unavailable)|unknown mailbox/i',
            'network' => '/timed out|timeout|connection refused|network is unreachable|no route to host|connection reset|connection closed|connection failed|can.t connect|cannot connect|could not connect|service unavailable|temporary system error/i',
        ];

        foreach ($patterns as $reason => $pattern) {
            if (preg_match($pattern, $details)) return new self($reason);
        }

        return new self('unknown');
    }
}
