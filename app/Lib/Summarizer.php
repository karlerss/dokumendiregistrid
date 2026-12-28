<?php

namespace App\Lib;

use App\Lib\LLM\AiProvider;

class Summarizer
{
    use HasOpenAIClient;

    private const PROMPT = <<<'PROMPT'
        You are a summarisation service that is used for summarising public government documents.
        Please summarise the following text.
        Try to find info with journalistic value.
        You must give the response in Estonian language.
        Use the html strong tag to highlight the most important phrases.
        Be brief and concise.
        Be specific, do not list topics, but give the most important points.
        The title must summarize the content.
        Use html list to list the most important points.
        Return response in the following format:
        {
            "title": "...",
            "summary_content_html": "..."
        }
        PROMPT;

    public function summarize(#[\SensitiveParameter] string $text)
    {
        if (config('pii.driver') !== 'openai') {
            return app(AiProvider::class)->getJson(self::PROMPT, $text, [
                'type' => 'object',
                'required' => ['title', 'summary_content_html'],
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string'],
                    'summary_content_html' => ['type' => 'string'],
                ],
            ]);
        }

        // Preserve the existing API summary model and its message format.
        $response = $this->getClient()->chat()->create([
            'model' => 'gpt-3.5-turbo-0125',
            'messages' => [
                ['role' => 'system', 'content' => self::PROMPT],
                ['role' => 'user', 'content' => $text],
            ],
        ]);

        return json_decode($response->choices[0]->message->content, true);
    }
}
