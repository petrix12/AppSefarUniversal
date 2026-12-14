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
            'tls' => '/certificate|ssl (?:error|failure)|tls (?:error|failure)|handshake/i',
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
