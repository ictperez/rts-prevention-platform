<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Repository\TemplateRepository;
use Rts\Domain\Template\ExpectedReplyContext;
use Rts\Domain\Template\MessageClass;
use Rts\Domain\Template\SmsTemplate;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\TemplateVariable;

final class PdoTemplateRepository implements TemplateRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(SmsTemplate $template): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO sms_templates (template_id, category, name, description, language, body,
                variables_json, message_class, expected_reply_context, enabled, max_length, version,
                created_at, updated_at, updated_by)
             VALUES (:id, :category, :name, :description, :language, :body, :variables, :class,
                :context, :enabled, :max_length, :version, :created, :updated, :by)
             ON CONFLICT(template_id) DO UPDATE SET
                name = excluded.name,
                description = excluded.description,
                body = excluded.body,
                variables_json = excluded.variables_json,
                message_class = excluded.message_class,
                expected_reply_context = excluded.expected_reply_context,
                enabled = excluded.enabled,
                max_length = excluded.max_length,
                version = excluded.version,
                updated_at = excluded.updated_at,
                updated_by = excluded.updated_by',
        )->execute([
            'id' => $template->templateId,
            'category' => $template->category->value,
            'name' => $template->name,
            'description' => $template->description,
            'language' => $template->language,
            'body' => $template->body,
            'variables' => json_encode(
                array_map(
                    static fn (TemplateVariable $v): array => [
                        'name' => $v->name,
                        'required' => $v->required,
                        'description' => $v->description,
                    ],
                    $template->variables,
                ),
                JSON_THROW_ON_ERROR,
            ),
            'class' => $template->messageClass->value,
            'context' => $template->expectedReplyContext->value,
            'enabled' => $template->enabled ? 1 : 0,
            'max_length' => $template->maxLength,
            'version' => $template->version,
            'created' => $template->createdAtMillis,
            'updated' => $template->updatedAtMillis,
            'by' => $template->updatedBy,
        ]);
    }

    public function find(string $templateId): ?SmsTemplate
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM sms_templates WHERE template_id = ?');
        $stmt->execute([$templateId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function activeFor(TemplateCategory $category, string $language = 'en-PH'): ?SmsTemplate
    {
        // Highest version wins, and only an enabled one is ever returned:
        // disabling a template is how an administrator stops a message, so the
        // send path must not be able to find a disabled one.
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM sms_templates
             WHERE category = ? AND language = ? AND enabled = 1
             ORDER BY version DESC LIMIT 1',
        );
        $stmt->execute([$category->value, $language]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function delete(string $templateId): void
    {
        $this->db->pdo->prepare('DELETE FROM sms_templates WHERE template_id = ?')->execute([$templateId]);
    }

    public function all(): array
    {
        return array_map($this->hydrate(...), $this->db->pdo->query(
            'SELECT * FROM sms_templates ORDER BY category, language',
        )->fetchAll());
    }

    private function hydrate(array $row): SmsTemplate
    {
        $variables = array_map(
            static fn (array $v): TemplateVariable => new TemplateVariable(
                (string) $v['name'],
                (bool) ($v['required'] ?? true),
                (string) ($v['description'] ?? ''),
            ),
            json_decode((string) $row['variables_json'], true, 512, JSON_THROW_ON_ERROR) ?: [],
        );

        return new SmsTemplate(
            templateId: (string) $row['template_id'],
            category: TemplateCategory::from((string) $row['category']),
            name: (string) $row['name'],
            description: (string) $row['description'],
            language: (string) $row['language'],
            body: (string) $row['body'],
            variables: array_values($variables),
            messageClass: MessageClass::from((string) $row['message_class']),
            expectedReplyContext: ExpectedReplyContext::parse((string) $row['expected_reply_context']),
            enabled: (bool) $row['enabled'],
            maxLength: (int) $row['max_length'],
            version: (int) $row['version'],
            createdAtMillis: (int) $row['created_at'],
            updatedAtMillis: (int) $row['updated_at'],
            updatedBy: (string) $row['updated_by'],
        );
    }
}
