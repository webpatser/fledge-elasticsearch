<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Namespaces;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Illuminate\Support\Collection;

use function Fledge\Async\async;

/**
 * The `inference` endpoints: manage inference endpoints (`put`, `get`,
 * `delete`, `update`), run them (`infer`) and read the common task types as
 * Collections (`embed`, `sparseEmbed`, `completion`, `rerank`). Every method
 * has an `*Async()` twin returning a Future.
 */
final readonly class Inference extends Namespaced
{
    /**
     * Create an inference endpoint (`PUT /_inference/{task}/{id}`).
     *
     * @param  array<string, mixed>  $settings  The `service_settings`.
     * @param  array<string, mixed>  $taskSettings
     * @param  array<string, mixed>  $chunkingSettings
     * @param  array<string, mixed>  $params  Query parameters (`timeout`).
     */
    public function put(string $id, string $task, string $service, array $settings = [], array $taskSettings = [], array $chunkingSettings = [], array $params = []): Response
    {
        $body = ['service' => $service, 'service_settings' => $settings === [] ? new \stdClass : $settings];

        if ($taskSettings !== []) {
            $body['task_settings'] = $taskSettings;
        }

        if ($chunkingSettings !== []) {
            $body['chunking_settings'] = $chunkingSettings;
        }

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_inference', $task, $id),
            Endpoint::query($params, ['timeout']),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $taskSettings
     * @param  array<string, mixed>  $chunkingSettings
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putAsync(string $id, string $task, string $service, array $settings = [], array $taskSettings = [], array $chunkingSettings = [], array $params = []): Future
    {
        return async($this->put(...), $id, $task, $service, $settings, $taskSettings, $chunkingSettings, $params);
    }

    /**
     * Get inference endpoints (`GET /_inference/[{task}/]{id}`); every
     * endpoint (`/_inference/_all`) when both are null, every endpoint of a
     * task type when only the task is given.
     */
    public function get(?string $id = null, ?string $task = null): Response
    {
        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_inference', $task, $id ?? '_all'),
            readOnly: true,
        );
    }

    /**
     * @return Future<Response>
     */
    public function getAsync(?string $id = null, ?string $task = null): Future
    {
        return async($this->get(...), $id, $task);
    }

    /**
     * Delete an inference endpoint (`DELETE /_inference/[{task}/]{id}`).
     * `force` also deletes it while pipelines use it, `dryRun` only lists what uses it.
     */
    public function delete(string $id, ?string $task = null, bool $force = false, bool $dryRun = false): Response
    {
        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_inference', $task, $id),
            Endpoint::query(['force' => $force ?: null, 'dry_run' => $dryRun ?: null], ['force', 'dry_run']),
        );
    }

    /**
     * @return Future<Response>
     */
    public function deleteAsync(string $id, ?string $task = null, bool $force = false, bool $dryRun = false): Future
    {
        return async($this->delete(...), $id, $task, $force, $dryRun);
    }

    /**
     * Update an inference endpoint (`PUT /_inference/[{task}/]{id}/_update`);
     * $settings is the request body (`service_settings`, `task_settings`).
     *
     * @param  array<string, mixed>  $settings
     */
    public function update(string $id, array $settings, ?string $task = null): Response
    {
        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_inference', $task, $id, '_update'),
            [],
            $settings,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return Future<Response>
     */
    public function updateAsync(string $id, array $settings, ?string $task = null): Future
    {
        return async($this->update(...), $id, $settings, $task);
    }

    /**
     * Run an inference endpoint (`POST /_inference/[{task}/]{id}`).
     *
     * @param  string|list<string>  $input
     * @param  array<string, mixed>  $taskSettings
     * @param  array<string, mixed>  $params  Query parameters (`timeout`).
     */
    public function infer(string $id, string|array $input, ?string $task = null, ?string $query = null, array $taskSettings = [], array $params = []): Response
    {
        $body = ['input' => $input];

        if ($query !== null) {
            $body['query'] = $query;
        }

        if ($taskSettings !== []) {
            $body['task_settings'] = $taskSettings;
        }

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_inference', $task, $id),
            Endpoint::query($params, ['timeout']),
            $body,
        );
    }

    /**
     * @param  string|list<string>  $input
     * @param  array<string, mixed>  $taskSettings
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function inferAsync(string $id, string|array $input, ?string $task = null, ?string $query = null, array $taskSettings = [], array $params = []): Future
    {
        return async($this->infer(...), $id, $input, $task, $query, $taskSettings, $params);
    }

    /**
     * Dense embeddings of the input, one vector per input: floats, or ints for
     * byte and bit endpoints (answered under `text_embedding_bytes` / `_bits`).
     *
     * @param  string|list<string>  $input
     * @param  array<string, mixed>  $taskSettings
     * @return Collection<int, list<float|int>>
     *
     * @throws \UnexpectedValueException when the response holds none of the three embedding keys
     */
    public function embed(string $id, string|array $input, array $taskSettings = []): Collection
    {
        $response = $this->infer($id, $input, 'text_embedding', taskSettings: $taskSettings);

        $data = $response->asArray();
        $key = array_find(['text_embedding', 'text_embedding_bytes', 'text_embedding_bits'], fn (string $key): bool => isset($data[$key]));

        if ($key === null) {
            throw new \UnexpectedValueException("The inference endpoint [{$id}] returned no text_embedding, text_embedding_bytes or text_embedding_bits result.");
        }

        /** @var list<list<float|int>> $vectors */
        $vectors = array_map(fn (array $row): array => $row['embedding'], $this->results($response, $key));

        return new Collection($vectors);
    }

    /**
     * @param  string|list<string>  $input
     * @param  array<string, mixed>  $taskSettings
     * @return Future<Collection<int, list<float|int>>>
     */
    public function embedAsync(string $id, string|array $input, array $taskSettings = []): Future
    {
        return async($this->embed(...), $id, $input, $taskSettings);
    }

    /**
     * Sparse embeddings of the input, one token => weight map per input.
     *
     * @param  string|list<string>  $input
     * @return Collection<int, array<string, float>>
     */
    public function sparseEmbed(string $id, string|array $input): Collection
    {
        $response = $this->infer($id, $input, 'sparse_embedding');

        /** @var list<array<string, float>> $vectors */
        $vectors = array_map(fn (array $row): array => $row['embedding'], $this->results($response, 'sparse_embedding'));

        return new Collection($vectors);
    }

    /**
     * @param  string|list<string>  $input
     * @return Future<Collection<int, array<string, float>>>
     */
    public function sparseEmbedAsync(string $id, string|array $input): Future
    {
        return async($this->sparseEmbed(...), $id, $input);
    }

    /**
     * Completions for the input: the text for a single input, a Collection of
     * texts for a list.
     *
     * @param  string|list<string>  $input
     * @param  array<string, mixed>  $taskSettings
     * @return string|Collection<int, string>
     */
    public function completion(string $id, string|array $input, array $taskSettings = []): string|Collection
    {
        $response = $this->infer($id, $input, 'completion', taskSettings: $taskSettings);
        $results = array_map(fn (array $row): string => (string) $row['result'], $this->results($response, 'completion'));

        return is_string($input) || count($input) === 1 ? ($results[0] ?? '') : new Collection($results);
    }

    /**
     * @param  string|list<string>  $input
     * @param  array<string, mixed>  $taskSettings
     * @return Future<string|Collection<int, string>>
     */
    public function completionAsync(string $id, string|array $input, array $taskSettings = []): Future
    {
        return async($this->completion(...), $id, $input, $taskSettings);
    }

    /**
     * Rerank documents against a query, in the order Elasticsearch returns
     * them (best first). `text` is set when the endpoint returns documents.
     *
     * @param  list<string>  $documents
     * @return Collection<int, array{index: int, score: float, text: string|null}>
     */
    public function rerank(string $id, string $query, array $documents, ?int $topN = null): Collection
    {
        $response = $this->infer($id, $documents, 'rerank', $query, $topN === null ? [] : ['top_n' => $topN]);

        return new Collection(array_map(fn (array $row): array => [
            'index' => (int) $row['index'],
            'score' => (float) $row['relevance_score'],
            'text' => isset($row['text']) ? (string) $row['text'] : null,
        ], $this->results($response, 'rerank')));
    }

    /**
     * The result rows under one task key of an inference response.
     *
     * @return list<array<string, mixed>>
     */
    private function results(Response $response, string $key): array
    {
        /** @var list<array<string, mixed>> */
        return array_values($response->asArray()[$key] ?? []);
    }

    /**
     * @param  list<string>  $documents
     * @return Future<Collection<int, array{index: int, score: float, text: string|null}>>
     */
    public function rerankAsync(string $id, string $query, array $documents, ?int $topN = null): Future
    {
        return async($this->rerank(...), $id, $query, $documents, $topN);
    }
}
