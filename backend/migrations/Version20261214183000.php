<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214183000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Assign unique colors to duplicate active categories for each user.';
    }

    public function up(Schema $schema): void
    {
        $categories = $this->connection->fetchAllAssociative(
            'SELECT id, user_id, color FROM categories
             WHERE user_id IS NOT NULL AND is_active = TRUE
             ORDER BY user_id, name, id',
        );
        $usedByUser = [];

        foreach ($categories as $category) {
            $userId = (string) $category['user_id'];
            $color = strtoupper((string) $category['color']);
            if (!isset($usedByUser[$userId][$color])) {
                $usedByUser[$userId][$color] = true;
                continue;
            }

            $categoryId = (string) $category['id'];
            $startHue = hexdec(substr(hash('sha256', $categoryId), 0, 8)) % 360;
            $newColor = null;
            for ($offset = 0; $offset < 360; ++$offset) {
                $candidate = $this->hslToHex(($startHue + $offset) % 360, 68, 46);
                if (!isset($usedByUser[$userId][$candidate])) {
                    $newColor = $candidate;
                    break;
                }
            }
            if ($newColor === null) {
                $newColor = $this->hslToHex($startHue, 72, 54);
            }

            $this->connection->update('categories', ['color' => $newColor], ['id' => $categoryId]);
            $usedByUser[$userId][$newColor] = true;
        }
    }

    public function down(Schema $schema): void
    {
    }

    private function hslToHex(int $hue, int $saturation, int $lightness): string
    {
        $h = $hue / 360;
        $s = $saturation / 100;
        $l = $lightness / 100;
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - ($l * $s);
        $p = 2 * $l - $q;
        $channel = static function (float $value) use ($p, $q): int {
            if ($value < 0) {
                $value += 1;
            } elseif ($value > 1) {
                $value -= 1;
            }
            if ($value < 1 / 6) {
                return (int) round(($p + (($q - $p) * 6 * $value)) * 255);
            }
            if ($value < 1 / 2) {
                return (int) round($q * 255);
            }
            if ($value < 2 / 3) {
                return (int) round(($p + (($q - $p) * (2 / 3 - $value) * 6)) * 255);
            }

            return (int) round($p * 255);
        };

        return sprintf('#%02X%02X%02X',
            $channel($h + 1 / 3),
            $channel($h),
            $channel($h - 1 / 3),
        );
    }
}
