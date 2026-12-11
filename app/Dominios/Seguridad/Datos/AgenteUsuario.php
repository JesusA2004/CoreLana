<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Datos;

/**
 * Analizador simple de user-agent (sin paquetes): solo navegador + versión mayor y sistema operativo.
 * Es informativo para el usuario; nunca se usa para decisiones de seguridad. El user-agent completo
 * no se persiste en el historial (minimización).
 */
final readonly class AgenteUsuario
{
    public function __construct(public ?string $navegador, public ?string $sistemaOperativo) {}

    public static function analizar(?string $agente): self
    {
        $agente = trim((string) $agente);

        if ($agente === '') {
            return new self(null, null);
        }

        return new self(self::navegador($agente), self::sistema($agente));
    }

    private static function navegador(string $ua): string
    {
        // El orden importa: Edge/Opera/Samsung incluyen "Chrome" y Chrome incluye "Safari".
        $patrones = [
            'CoreLana' => '/CoreLana[\/ ]([\d]+)/i',
            'Edge' => '/Edg(?:e|A|iOS)?\/(\d+)/',
            'Opera' => '/(?:OPR|Opera)\/(\d+)/',
            'Samsung Internet' => '/SamsungBrowser\/(\d+)/',
            'Firefox' => '/(?:Firefox|FxiOS)\/(\d+)/',
            'Chrome' => '/(?:Chrome|CriOS)\/(\d+)/',
            'Safari' => '/Version\/(\d+)[\d.]* .*Safari\//',
            'Expo' => '/Expo\/(\d+)/i',
            'okhttp' => '/okhttp\/(\d+)/i',
            'CFNetwork' => '/CFNetwork\/(\d+)/',
        ];

        foreach ($patrones as $nombre => $patron) {
            if (preg_match($patron, $ua, $m) === 1) {
                return $nombre.' '.$m[1];
            }
        }

        if (preg_match('/^([A-Za-z][\w.-]{1,30})\/(\d+)/', $ua, $m) === 1) {
            return mb_substr($m[1].' '.$m[2], 0, 60);
        }

        return 'Desconocido';
    }

    private static function sistema(string $ua): string
    {
        return match (true) {
            preg_match('/Windows NT 10/', $ua) === 1 => 'Windows 10/11',
            preg_match('/Windows NT (\d+\.\d+)/', $ua, $m) === 1 => 'Windows NT '.$m[1],
            preg_match('/Android (\d+)/', $ua, $m) === 1 => 'Android '.$m[1],
            preg_match('/(?:iPhone|iPad|iPod).*? OS (\d+)/', $ua, $m) === 1 => 'iOS '.$m[1],
            preg_match('/CrOS/', $ua) === 1 => 'ChromeOS',
            preg_match('/Mac OS X (\d+)[_.](\d+)/', $ua, $m) === 1 => 'macOS '.$m[1].'.'.$m[2],
            preg_match('/Darwin/', $ua) === 1 => 'iOS/macOS',
            preg_match('/Linux/', $ua) === 1 => 'Linux',
            default => 'Desconocido',
        };
    }
}
