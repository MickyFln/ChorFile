<?php
declare(strict_types=1);

namespace ChorFile\Service;

use PDO;
use Throwable;

/**
 * Lädt und speichert globale Einstellungen aus der Tabelle `settings` (inkl. updated_at für Cache-Busting).
 */
final class SettingsService
{
    public const DEFAULT_THEME_COLOR = '#4f46e5';

    /** @var array<string, string> Hex (600) => Label */
    public const THEME_PRESETS = [
        '#4f46e5' => 'Indigo',
        '#2563eb' => 'Blau',
        '#0d9488' => 'Petrol',
        '#059669' => 'Smaragd',
        '#be123c' => 'Weinrot',
        '#dc2626' => 'Rot',
        '#7c3aed' => 'Violett',
        '#475569' => 'Schiefer',
    ];

    private const DEFAULTS = [
        'choir_name'       => 'Chor-Archiv',
        'logo_path'        => null,
        'favicon_path'     => null,
        'enable_web_share' => '1',
        'theme_color'      => self::DEFAULT_THEME_COLOR,
    ];

    /** @var array<string, ?string>|null */
    private ?array $values = null;

    /** @var array<string, int> */
    private array $timestamps = [];

    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string, ?string> */
    public function all(bool $reload = false): array
    {
        if ($this->values !== null && !$reload) {
            return $this->values;
        }
        $this->values = self::DEFAULTS;
        $this->timestamps = [];

        try {
            $rows = $this->pdo->query(
                'SELECT setting_key, setting_value, UNIX_TIMESTAMP(updated_at) AS ts FROM settings'
            )->fetchAll();
            foreach ($rows as $row) {
                $key = (string) $row['setting_key'];
                $this->values[$key] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
                $this->timestamps[$key] = (int) ($row['ts'] ?? 0);
            }
        } catch (Throwable $e) {
            // Fallback auf Defaults (z. B. bevor migration_01_update.sql ausgeführt wurde)
            error_log('Settings konnten nicht geladen werden: ' . $e->getMessage());
        }

        return $this->values;
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $all = $this->all();
        $val = $all[$key] ?? null;
        return ($val === null || $val === '') ? $default : $val;
    }

    public function choirName(): string
    {
        return $this->get('choir_name', 'Chor-Archiv') ?? 'Chor-Archiv';
    }

    public function webShareEnabled(): bool
    {
        return $this->get('enable_web_share', '1') === '1';
    }

    public function themeColor(): string
    {
        $val = strtolower((string) $this->get('theme_color', self::DEFAULT_THEME_COLOR));
        return preg_match('/^#[0-9a-f]{6}$/', $val) ? $val : self::DEFAULT_THEME_COLOR;
    }

    /**
     * Erzeugt eine vollständige 50..950 Tailwind-Farbpalette als Hex-Werte aus der gewählten Hauptfarbe (Stufe 600).
     * @return array<string, string>
     */
    public function themePalette(): array
    {
        return array_map(
            static fn(array $rgb): string => sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]),
            $this->themePaletteChannels()
        );
    }

    /**
     * Erzeugt die 50..950 Theme-Farbpalette als RGB-Tripel ("r g b") für CSS-Variablen mit Alpha-Support.
     * @return array<string, string>
     */
    public function themePaletteRgb(): array
    {
        return array_map(
            static fn(array $rgb): string => sprintf('%d %d %d', $rgb[0], $rgb[1], $rgb[2]),
            $this->themePaletteChannels()
        );
    }

    /** @return array<string, array{0:int,1:int,2:int}> */
    private function themePaletteChannels(): array
    {
        $hex = $this->themeColor();
        $r = (int) hexdec(substr($hex, 1, 2));
        $g = (int) hexdec(substr($hex, 3, 2));
        $b = (int) hexdec(substr($hex, 5, 2));

        $mix = static function (int $r, int $g, int $b, int $tr, int $tg, int $tb, float $ratio): array {
            $nr = (int) round($r + ($tr - $r) * $ratio);
            $ng = (int) round($g + ($tg - $g) * $ratio);
            $nb = (int) round($b + ($tb - $b) * $ratio);
            return [max(0, min(255, $nr)), max(0, min(255, $ng)), max(0, min(255, $nb))];
        };

        return [
            '50'  => $mix($r, $g, $b, 255, 255, 255, 0.93),
            '100' => $mix($r, $g, $b, 255, 255, 255, 0.85),
            '200' => $mix($r, $g, $b, 255, 255, 255, 0.70),
            '300' => $mix($r, $g, $b, 255, 255, 255, 0.50),
            '400' => $mix($r, $g, $b, 255, 255, 255, 0.28),
            '500' => $mix($r, $g, $b, 255, 255, 255, 0.12),
            '600' => [$r, $g, $b],
            '700' => $mix($r, $g, $b, 0, 0, 0, 0.16),
            '800' => $mix($r, $g, $b, 0, 0, 0, 0.30),
            '900' => $mix($r, $g, $b, 0, 0, 0, 0.44),
            '950' => $mix($r, $g, $b, 0, 0, 0, 0.62),
        ];
    }

    public function logoPath(): ?string
    {
        return $this->get('logo_path');
    }

    public function faviconPath(): ?string
    {
        return $this->get('favicon_path');
    }

    /** Liefert den relativen Pfad inkl. Cache-Busting (?v=...) oder null. */
    public function versionedPath(string $key): ?string
    {
        $path = $this->get($key);
        if ($path === null) {
            return null;
        }
        $ts = $this->timestamps[$key] ?? 0;
        return $ts > 0 ? $path . '?v=' . $ts : $path;
    }

    /** Favicon-Pfad mit automatischem Fallback auf logo_path. */
    public function effectiveFaviconPath(): ?string
    {
        return $this->versionedPath('favicon_path') ?? $this->versionedPath('logo_path');
    }

    public function set(string $key, ?string $value): void
    {
        $this->pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        )->execute([$key, $value]);
        $this->values = null;
    }

    /** @param array<string, ?string> $pairs */
    public function setMany(array $pairs): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        foreach ($pairs as $key => $value) {
            $stmt->execute([$key, $value]);
        }
        $this->values = null;
    }
}
