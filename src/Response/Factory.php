<?php

namespace Maicol07\Flarum\Api\Response;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection as LaravelCollection;
use Maicol07\Flarum\Api\Resource\Collection;
use Maicol07\Flarum\Api\Resource\Item;
use Maicol07\Flarum\Api\Resource\Token;
use Psr\Http\Message\ResponseInterface;
use UnexpectedValueException;

class Factory
{
    public static function build(ResponseInterface $response)
    {
        if ($response->getStatusCode() === 204) {
            return true;
        }

        $body = $response->getBody()->getContents();

        if (empty($body)) {
            return null;
        }

        $json = json_decode($body, true);

        if (!is_array($json)) {
            throw new UnexpectedValueException('The response is not a JSON document.');
        }

        // Check if token is requested
        if (Arr::exists($json, 'token')) {
            return new Token($json);
        }

        if (!array_key_exists('data', $json)) {
            throw new UnexpectedValueException('The response has no data.');
        }

        $data = $json['data'];
        $included = Arr::get($json, 'included', []);

        // Sets included values to global store.
        if (!empty($included)) {
            (new LaravelCollection($included))
                ->groupBy('type')
                ->each(function (LaravelCollection $items) {
                    (new Collection($items->all()))->cache();
                });
        }

        if ($data === null) {
            return null;
        }

        // Collection, paginated and possibly empty
        if (!array_key_exists('type', $data)) {
            return (new Collection($data))->cache();
        }

        return (new Item($data))->cache();
    }
}
