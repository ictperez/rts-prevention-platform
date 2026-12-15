<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Template\SmsTemplate;
use Rts\Domain\Template\TemplateCategory;

/**
 * Templates as editable records (CLAUDE.md §7.1).
 *
 * Behind an interface like every other store, so the eventual admin screen and
 * the send path talk to the same thing.
 */
interface TemplateRepository
{
    public function save(SmsTemplate $template): void;

    public function find(string $templateId): ?SmsTemplate;

    /** The enabled template for a category, or null when none is active. */
    public function activeFor(TemplateCategory $category, string $language = 'en-PH'): ?SmsTemplate;

    /** Removes a template; texts already sent keep its id. */
    public function delete(string $templateId): void;

    /** @return list<SmsTemplate> */
    public function all(): array;
}
