<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Prompts;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;
use Sopheak\Core\Mcp\Contracts\McpPrompt;

/**
 * One prompt the app registered in `record.mcp.prompts`, published through
 * laravel/mcp. The legacy driver renders the same {@see McpPrompt}.
 */
final class CatalogPrompt extends Prompt
{
    public function __construct(private readonly McpPrompt $prompt)
    {
        $this->name = $prompt->name();
        $this->title = Str::headline($prompt->name());
        $this->description = $prompt->description();
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return array_map(
            static fn (array $argument): Argument => new Argument($argument['name'], $argument['description'], (bool) ($argument['required'] ?? false)),
            $this->prompt->arguments()
        );
    }

    public function handle(Request $request): ResponseFactory
    {
        // laravel/mcp binds the current call as `mcp.request`. The Request injected into
        // handle() can be one the container already built for an earlier call, so the
        // bound one is the reliable source of this call's arguments.
        $current = app()->bound('mcp.request') ? app('mcp.request') : $request;
        $arguments = $current->all();

        // laravel/mcp turns a ValidationException into an invalid-params error (-32602),
        // which is what the legacy driver answers for a missing required argument.
        foreach ($this->prompt->arguments() as $argument) {
            if (($argument['required'] ?? false) && !isset($arguments[$argument['name']])) {
                throw ValidationException::withMessages([$argument['name'] => 'Missing required argument: ' . $argument['name']]);
            }
        }

        $messages = $this->prompt->messages(array_map(strval(...), array_filter($arguments, is_scalar(...))));

        return Response::make(array_map(
            static fn (array $message): Response => 'assistant' === $message['role']
                ? Response::text($message['text'])->asAssistant()
                : Response::text($message['text']),
            $messages
        ));
    }
}
