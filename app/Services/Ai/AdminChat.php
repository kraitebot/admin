<?php

declare(strict_types=1);

namespace App\Services\Ai;

use BrunoCFalcao\AiBridge\Resolver\AiResolver;
use InvalidArgumentException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;

/**
 * One-shot chat exchange through a named ai-bridge connection, with that
 * connection's fallback chain and reasoning effort.
 */
class AdminChat
{
    public function __construct(private readonly AiResolver $resolver) {}

    /**
     * Messages use the role/content shape. System turns become the agent's
     * instructions, the last user turn is the prompt and the rest is history.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    public function send(array $messages, string $connection): string
    {
        $instructions = [];
        $history = [];

        foreach ($messages as $message) {
            match ($message['role']) {
                'system' => $instructions[] = $message['content'],
                'assistant' => $history[] = new AssistantMessage($message['content']),
                default => $history[] = new UserMessage($message['content']),
            };
        }

        $prompt = array_pop($history);

        if (! $prompt instanceof UserMessage) {
            throw new InvalidArgumentException('A chat exchange must end with a user message.');
        }

        return $this->resolver
            ->agent($connection, instructions: implode("\n\n", $instructions), messages: $history)
            ->prompt((string) $prompt->content, provider: $this->resolver->using($connection))
            ->text;
    }
}
