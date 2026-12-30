<?php

namespace Maicol07\Flarum\Api;

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Arr;
use Maicol07\Flarum\Api\Response\Factory;
use Psr\Http\Message\ResponseInterface;

/**
 * Class Client
 * @package Maicol07\Flarum\Api
 * @mixin Fluent
 */
class Client
{
    /** @var Cache Cache of the last client created or used */
    protected static $cache;
    /** @var Cache Cache of this client: the IDs of different forums must not mix */
    protected $ownCache;
    /** @var \GuzzleHttp\Client */
    protected $client;
    /** @var Fluent */
    protected $fluent;
    /** @var bool Whether an API token has been provided. */
    protected $authorized = false;
    /** @var bool Whether to refuse the methods requiring authorization when not authorized. */
    protected $strict = true;

    /**
     * Client constructor.
     *
     * @param string $host Full FQDN hostname to your Flarum forum, eg http://example.com/forum
     * @param array $authorization Holding the API token in the "token" key and optionally, for API keys,
     *                             the ID of the user to act as in the "userId" key (default: 1, usually the admin).
     * @param array $options Custom options for the HTTP Client
     */
    public function __construct(string $host, array $authorization = [], array $options = [])
    {
        // Header names are case-insensitive: lowercase them so that the custom ones replace the default ones.
        $options['headers'] = array_merge(
            array_change_key_case($this->getHeaders($authorization)),
            array_change_key_case($options['headers'] ?? [])
        );

        $this->client = new \GuzzleHttp\Client(array_merge(['base_uri' => "$host/api/"], $options));

        $this->fluent = new Fluent($this);

        $this->ownCache = new Cache(new ArrayStore);
        static::$cache = $this->ownCache;
    }

    /**
     * Request to Flarum the specified resource
     *
     * @return bool|Resource\Collection|Resource\Item|Resource\Token|null
     *
     * @noinspection PhpInconsistentReturnPointsInspection
     * @noinspection MissingReturnTypeInspection
     */
    public function request()
    {
        static::$cache = $this->ownCache;

        $method = $this->fluent->getMethod();

        $options = $this->getVariablesForMethod();

        // Guzzle merges the client default headers into these.
        $headers = $this->fluent->getHeaders();
        if (!empty($headers)) {
            $options = array_merge($options, ['headers' => $headers]);
        }

        try {
            $response = $this->client->request(strtoupper($method), (string)$this->fluent, $options);
            assert($response instanceof ResponseInterface);
        } finally {
            // Reset the fluent builder for a new request.
            $this->fluent->reset();
        }

        /** @noinspection NotOptimalIfConditionsInspection */
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            return Factory::build($response);
        }
    }

    /**
     * Get request headers
     *
     * @param array $authorization
     *
     * @return string[]
     */
    protected function getHeaders(array $authorization = []): array
    {
        $headers = [
            'Accept' => 'application/vnd.api+json, application/json',
            'User-Agent' => 'Maicol07 Flarum Api Client'
        ];

        $token = Arr::get($authorization, 'token');

        if ($token) {
            $this->authorized = true;
            $userId = Arr::get($authorization, 'userId', 1);
            Arr::set($headers, 'Authorization', "Token $token; userId=$userId");
        }

        return $headers;
    }

    /**
     * Get the cache object of the last client created or used
     *
     * @return Cache
     */
    public static function getCache(): Cache
    {
        return self::$cache;
    }

    /**
     * Get body variables
     *
     * @return array|array[]
     */
    protected function getVariablesForMethod(): array
    {
        $variables = $this->fluent->getVariables();

        if (empty($variables)) {
            return [];
        }

        if ($this->fluent->getMethod() === 'get') {
            return $variables;
        }

        if (in_array($this->fluent->getType(), $this->fluent->typesWithoutJsonApi, true)) {
            return ['json' => $variables];
        }

        return ['json' => ['data' => $variables]];
    }

    /**
     * @param string $name
     * @param mixed $arguments
     * @return false|mixed
     *
     * @noinspection MissingReturnTypeInspection
     * @noinspection MissingParameterTypeDeclarationInspection
     */
    public function __call(string $name, $arguments)
    {
        return $this->fluent->{$name}(...$arguments);
    }

    public function getFluent(): Fluent
    {
        return $this->fluent;
    }

    public function getClient(): \GuzzleHttp\Client
    {
        return $this->client;
    }


    public function isStrict(): bool
    {
        return $this->strict;
    }

    public function setStrict(bool $strict): Client
    {
        $this->strict = $strict;
        return $this;
    }

    /**
     * Checks if user is authorized (an authorization header with the api token exists)
     *
     * @return bool
     */
    public function isAuthorized(): bool
    {
        return $this->authorized;
    }
}
