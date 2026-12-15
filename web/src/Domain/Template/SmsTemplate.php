<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * An editable SMS template (CLAUDE.md §7.3, DATA_MODEL.md §4.10).
 *
 * **Templates are data, not code.** §7.1 requires that administrators can add,
 * edit, disable and remove them through an interface rather than by editing
 * source - so they live in a repository and carry a version, and every rendered
 * message records which template and version produced it. A message sent last
 * March has to be explainable this March.
 *
 * Every field below is from the specified record shape. Nothing is invented.
 */
final readonly class SmsTemplate
{
    /**
     * @param list<TemplateVariable> $variables declared; anything else is undeclared
     */
    public function __construct(
        public string $templateId,
        public TemplateCategory $category,
        public string $name,
        public string $description,
        /** e.g. `en-PH`, `fil-PH`. */
        public string $language,
        public string $body,
        public array $variables,
        public MessageClass $messageClass,
        public ExpectedReplyContext $expectedReplyContext,
        public bool $enabled,
        public int $maxLength,
        public int $version,
        public int $createdAtMillis,
        public int $updatedAtMillis,
        public string $updatedBy,
    ) {
    }

    /** @return list<string> placeholder names actually used in the body */
    public function placeholders(): array
    {
        preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', $this->body, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> */
    public function requiredVariableNames(): array
    {
        return array_values(array_map(
            static fn (TemplateVariable $v): string => $v->name,
            array_filter($this->variables, static fn (TemplateVariable $v): bool => $v->required),
        ));
    }

    public function declares(string $name): bool
    {
        foreach ($this->variables as $variable) {
            if ($variable->name === $name) {
                return true;
            }
        }

        return false;
    }

    /** A new version of the same template. Editing never mutates in place. */
    public function withBody(string $body, string $updatedBy, int $atMillis): self
    {
        return new self(
            $this->templateId,
            $this->category,
            $this->name,
            $this->description,
            $this->language,
            $body,
            $this->variables,
            $this->messageClass,
            $this->expectedReplyContext,
            $this->enabled,
            $this->maxLength,
            $this->version + 1,
            $this->createdAtMillis,
            $atMillis,
            $updatedBy,
        );
    }

    /**
     * The same wording and version, renderable although it is switched off:
     * for a text a person chose to send by hand. Never stored.
     */
    public function asChosenByHand(): self
    {
        return new self(
            $this->templateId, $this->category, $this->name, $this->description, $this->language, $this->body,
            $this->variables, $this->messageClass, $this->expectedReplyContext, true, $this->maxLength,
            $this->version, $this->createdAtMillis, $this->updatedAtMillis, $this->updatedBy,
        );
    }

    public function withEnabled(bool $enabled, string $updatedBy, int $atMillis): self
    {
        return new self(
            $this->templateId,
            $this->category,
            $this->name,
            $this->description,
            $this->language,
            $this->body,
            $this->variables,
            $this->messageClass,
            $this->expectedReplyContext,
            $enabled,
            $this->maxLength,
            $this->version + 1,
            $this->createdAtMillis,
            $atMillis,
            $updatedBy,
        );
    }

    /** The same record, on or off, before it is first stored: no new version. */
    public function startingAs(bool $enabled): self
    {
        return new self(
            $this->templateId, $this->category, $this->name, $this->description, $this->language, $this->body,
            $this->variables, $this->messageClass, $this->expectedReplyContext, $enabled, $this->maxLength,
            $this->version, $this->createdAtMillis, $this->updatedAtMillis, $this->updatedBy,
        );
    }
}
