<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Inbound\KeywordMeaning;
use Rts\Domain\Inbound\Rule;

/**
 * The words and phrases staff added to the reply reader. Stored normalized
 * (upper case, no accents, as the classifier sees a reply), one meaning each.
 */
final class ReplyKeywords
{
    /** @var list<array{id: string, phrase: string, meaning: KeywordMeaning, by: string, at: int}>|null */
    private ?array $cache = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{id: string, phrase: string, meaning: KeywordMeaning, by: string, at: int}> */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        try {
            $rows = $this->db->pdo->query('SELECT * FROM reply_keywords ORDER BY meaning, phrase')->fetchAll();
        } catch (\PDOException) {
            return []; // not installed yet: the built-in words only
        }
        $out = [];
        foreach ($rows as $r) {
            $meaning = KeywordMeaning::tryFrom((string) $r['meaning']);
            if ($meaning !== null) {
                $out[] = ['id' => (string) $r['keyword_id'], 'phrase' => (string) $r['phrase'], 'meaning' => $meaning,
                    'by' => (string) $r['created_by'], 'at' => (int) $r['created_at']];
            }
        }

        return $this->cache = $out;
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $k) {
            if ($k['id'] === $id) {
                return $k;
            }
        }

        return null;
    }

    public function findPhrase(string $normalized): ?array
    {
        foreach ($this->all() as $k) {
            if ($k['phrase'] === $normalized) {
                return $k;
            }
        }

        return null;
    }

    public function add(string $normalized, KeywordMeaning $meaning, string $by, int $at): string
    {
        $id = 'kw_' . bin2hex(random_bytes(6));
        $this->db->pdo->prepare('INSERT INTO reply_keywords (keyword_id, phrase, meaning, created_by, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $normalized, $meaning->value, $by, $at]);
        $this->cache = null;

        return $id;
    }

    public function remove(string $id): void
    {
        $this->db->pdo->prepare('DELETE FROM reply_keywords WHERE keyword_id = ?')->execute([$id]);
        $this->cache = null;
    }

    /** @return list<Rule> the dictionary entries */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->all() as $k) {
            $rule = $k['meaning']->rule($k['id'], $k['phrase']);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /** A short mark for the dictionary version: changes whenever the list does. */
    public function versionMark(): string
    {
        $all = $this->all();

        return 'staff' . count($all) . '-' . substr(md5(implode('|', array_map(
            static fn (array $k): string => $k['phrase'] . '=' . $k['meaning']->value,
            $all,
        ))), 0, 6);
    }

    /** @return list<string> phrases, lower case, that mean "no answer needed" or "a question" */
    public function phrases(KeywordMeaning $meaning): array
    {
        return array_values(array_map(
            static fn (array $k): string => mb_strtolower($k['phrase']),
            array_filter($this->all(), static fn (array $k): bool => $k['meaning'] === $meaning),
        ));
    }
}
