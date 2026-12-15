<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Template\TextLanguage;

/**
 * The wording each island group gets, as switched on the SMS templates
 * screen (owner, 2026-12-15). Holds only the current choice; every change is
 * also in `staff_audit`. A missing or unreadable row means the owner's
 * starting choice: Luzon Tagalog, the Visayas and Mindanao English.
 */
final class AreaLanguages
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string,string> island group => fil-PH or en-PH */
    public function all(): array
    {
        $areas = TextLanguage::DEFAULT_AREAS;
        try {
            foreach ($this->db->pdo->query('SELECT island_group, language FROM area_languages')->fetchAll() as $row) {
                $group = (string) $row['island_group'];
                $language = (string) $row['language'];
                if (isset($areas[$group]) && isset(TextLanguage::ALL[$language])) {
                    $areas[$group] = $language;
                }
            }
        } catch (\PDOException) {
            // The starting choice, rather than no texts at all.
        }

        return $areas;
    }

    public function set(string $group, string $language, string $by, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO area_languages (island_group, language, updated_at, updated_by) VALUES (?, ?, ?, ?)
             ON CONFLICT(island_group) DO UPDATE SET language = excluded.language,
                updated_at = excluded.updated_at, updated_by = excluded.updated_by',
        )->execute([$group, $language, $atMillis, $by]);
    }
}
