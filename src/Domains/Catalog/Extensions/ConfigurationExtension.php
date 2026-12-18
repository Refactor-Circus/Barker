<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Extensions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ConfigurationQuestion;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;

/**
 * `extensions.configuration`: an item that needs configuring gets product
 * `metadata["{ns}.configuration"] = {status, questions[]}` from the
 * `OptionSource`, and an `info` `{ns}.configuration_review` message.
 * `status` is `required` (questions known), `unknown` (none known) or
 * `unavailable` (the source failed).
 */
final readonly class ConfigurationExtension implements ProductExtension
{
    public function __construct(private Repository $config) {}

    public function key(): string
    {
        return 'configuration';
    }

    public function extend(ProductContext $context): ExtensionResult
    {
        if (! $context->item->requiresConfiguration || ! (bool) $this->config->get('barker.extensions.configuration.enabled', false)) {
            return ExtensionResult::empty();
        }

        $questions = $context->questions ?? [];
        $status = match (true) {
            $context->configurationFailed => 'unavailable',
            $questions === [] => 'unknown',
            default => 'required',
        };
        $content = __('barker::catalog.configuration_review', ['id' => $context->item->id]);

        return new ExtensionResult(
            metadata: [$context->key('configuration') => [
                'status' => $status,
                'questions' => array_map(fn (ConfigurationQuestion $question): array => $question->toArray(), $questions),
            ]],
            messages: [Message::info(is_string($content) ? $content : 'configuration_review', $context->key('configuration_review'), $context->path)],
        );
    }
}
