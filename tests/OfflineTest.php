<?php

namespace Maicol07\Flarum\Api\Tests;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\Store;
use Maicol07\Flarum\Api\Cache;
use Maicol07\Flarum\Api\Client;
use Maicol07\Flarum\Api\Exceptions\InvalidArgumentException;
use Maicol07\Flarum\Api\Exceptions\UnauthorizedRequestMethodException;
use Maicol07\Flarum\Api\Models\Discussion;
use Maicol07\Flarum\Api\Models\Model;
use Maicol07\Flarum\Api\Resource\Collection;
use Maicol07\Flarum\Api\Resource\Item;
use Maicol07\Flarum\Api\Resource\Token;
use Psr\Http\Message\RequestInterface;

/**
 * Tests on mocked HTTP responses: no Flarum instance needed.
 */
class OfflineTest extends \PHPUnit\Framework\TestCase
{
    private const DISCUSSION = '{"data":{"type":"discussions","id":"1","attributes":{"title":"Foo"}}}';

    /** @var array[] Requests sent by the clients of the current test */
    private $history = [];

    private function client(string $body = self::DISCUSSION, int $status = 200, array $authorization = ['token' => 'secret'], array $options = []): Client
    {
        // The same response answers every request of the test.
        $handler = HandlerStack::create(new MockHandler([
            new Response($status, [], $body),
            new Response($status, [], $body)
        ]));
        $handler->push(Middleware::history($this->history));

        $client = new Client('https://forum.test', $authorization, array_merge(['handler' => $handler], $options));
        Model::setDispatcher($client);

        return $client;
    }

    private function lastRequest(): RequestInterface
    {
        return end($this->history)['request'];
    }

    private function assertSent(string $method, string $uri, ?array $json = null): void
    {
        $request = $this->lastRequest();
        self::assertSame($method, $request->getMethod());
        self::assertSame("https://forum.test/api/$uri", (string) $request->getUri());
        self::assertSame($json, json_decode((string) $request->getBody(), true));
    }

    /** @test */
    public function buildsTheUrl(): void
    {
        $this->client()->discussions(3)->include('user')->include('tags')->offset(2)->filter(['q' => 'a b'])->request();
        $this->assertSent('GET', 'discussions/3?include=user,tags&page%5Boffset%5D=2&filter%5Bq%5D=a+b');
    }

    /** @test */
    public function supportsPageAndUsernames(): void
    {
        $client = $this->client();

        $client->discussions()->page(2)->request();
        $this->assertSent('GET', 'discussions?page=2');

        $client->users('john')->request();
        $this->assertSent('GET', 'users/john?bySlug=1');
    }

    /** @test */
    public function getArgumentsAreGuzzleOptions(): void
    {
        $this->client()->discussions()->get(['query' => ['sort' => 'title']])->request();
        $this->assertSent('GET', 'discussions?sort=title');
    }

    /** @test */
    public function wrapsTheBodyInDataExceptForTokens(): void
    {
        $client = $this->client();

        $client->discussions()->post(['type' => 'discussions'])->request();
        $this->assertSent('POST', 'discussions', ['data' => ['type' => 'discussions']]);

        $client->token()->post(['identification' => 'john'])->request();
        $this->assertSent('POST', 'token', ['identification' => 'john']);
    }

    /** @test */
    public function wrapsRelationshipsInData(): void
    {
        $client = $this->client();
        $tag = ['type' => 'tags', 'id' => '1'];

        $client->discussions()->post(['relationships' => ['tags' => [$tag], 'user' => ['data' => null]]])->request();
        $this->assertSent('POST', 'discussions', ['data' => [
            'relationships' => ['tags' => ['data' => [$tag]], 'user' => ['data' => null]]
        ]]);
    }

    /** @test */
    public function setsASingleVariable(): void
    {
        $client = $this->client();
        $client->setVariables(['foo' => 1]);

        self::assertSame(['foo' => 1], $client->getFluent()->getVariables());
    }

    /** @test */
    public function sendsHeadersAndResetsThemAfterTheRequest(): void
    {
        $client = $this->client();

        $client->discussions()->header(['X-Foo' => 'bar'])->request();
        self::assertSame('bar', $this->lastRequest()->getHeaderLine('X-Foo'));
        self::assertSame('Token secret; userId=1', $this->lastRequest()->getHeaderLine('Authorization'));

        $client->request();
        self::assertFalse($this->lastRequest()->hasHeader('X-Foo'));
        $this->assertSent('GET', '');
    }

    /** @test */
    public function strictModeRequiresAuthorization(): void
    {
        $client = $this->client(self::DISCUSSION, 200, []);
        self::assertFalse($client->isAuthorized());

        $client->setStrict(false)->discussions()->post(['a' => 1])->request();
        $this->assertSent('POST', 'discussions', ['data' => ['a' => 1]]);

        $client->setStrict(true);
        $this->expectException(UnauthorizedRequestMethodException::class);
        $client->discussions()->post(['a' => 1]);
    }

    /** @test */
    public function refusedRequestsDoNotLeakIntoTheNextOne(): void
    {
        $client = $this->client(self::DISCUSSION, 200, []);

        try {
            $client->discussions()->post(['a' => 1]);
            self::fail('The request should have been refused.');
        } catch (UnauthorizedRequestMethodException $exception) {
            $client->users()->request();
        }

        $this->assertSent('GET', 'users');
    }

    /**
     * @test
     * @dataProvider unavailableMethods
     */
    public function refusesUnavailableMethods(string $method): void
    {
        $this->expectException(\BadMethodCallException::class);
        $this->client()->{$method}();
    }

    public function unavailableMethods(): array
    {
        return ['unknown' => ['nope'], 'protected' => ['getVariablesForMethod']];
    }

    /** @test */
    public function buildsTheResponse(): void
    {
        self::assertTrue($this->client('', 204)->request());
        self::assertNull($this->client('')->request());

        $token = $this->client('{"token":"abc","userId":3}')->request();
        self::assertInstanceOf(Token::class, $token);
        self::assertSame('abc', $token->token);
        self::assertSame(3, $token->userId);

        $item = $this->client()->request();
        self::assertInstanceOf(Item::class, $item);
        self::assertSame(1, $item->id);
        self::assertSame('Foo', $item->title);
        self::assertSame($item->id, Client::getCache()->get(1, null, 'discussions')->id);

        $collection = $this->client('{"data":[{"type":"tags","id":"4"},{"type":"tags","id":"5"}]}')->request();
        self::assertInstanceOf(Collection::class, $collection);
        self::assertSame([4, 5], $collection->collect()->keys()->all());
    }

    /** @test */
    public function resolvesRelationshipsFromIncluded(): void
    {
        $item = $this->client('{
            "data": {"type": "discussions", "id": "1", "relationships": {
                "user": {"data": {"type": "users", "id": "2"}},
                "tags": {"data": [{"type": "tags", "id": "2"}]}
            }},
            "included": [
                {"type": "users", "id": "2", "attributes": {"username": "john"}},
                {"type": "tags", "id": "2", "attributes": {"name": "General"}}
            ]
        }')->request();

        self::assertSame('john', $item->user->username);
        self::assertSame('General', $item->tags[2]->name);
    }

    /** @test */
    public function acceptsEmptyRelationships(): void
    {
        $item = $this->client('{"data":{"type":"posts","id":"1","relationships":{"editedUser":{"data":null},"likes":{"data":[]}}}}')->request();

        self::assertSame(['editedUser' => [], 'likes' => []], $item->relationships);
    }

    /** @test */
    public function acceptsNonNumericRelationshipIds(): void
    {
        $item = $this->client('{"data":{"type":"posts","id":"1","relationships":{"poll":{"data":{"type":"polls","id":"abc"}}}}}')->request();

        self::assertNull($item->relationships['poll']);
    }

    /** @test */
    public function buildsEmptyCollections(): void
    {
        $collection = $this->client('{"data":[]}')->discussions()->request();

        self::assertInstanceOf(Collection::class, $collection);
        self::assertCount(0, $collection->collect());
    }

    /**
     * @test
     * @dataProvider unexpectedBodies
     */
    public function refusesUnexpectedBodies(string $body): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->client($body)->request();
    }

    public function unexpectedBodies(): array
    {
        return ['not JSON' => ['<html></html>'], 'no data' => ['{"foo":1}']];
    }

    /** @test */
    public function acceptsNullData(): void
    {
        self::assertNull($this->client('{"data":null}')->request());
    }

    /** @test */
    public function postsWithoutAnEndpoint(): void
    {
        $this->client()->post(['a' => 1])->request();
        $this->assertSent('POST', '', ['data' => ['a' => 1]]);
    }

    /** @test */
    public function mergesCustomHeadersWithTheDefaultOnes(): void
    {
        $this->client(self::DISCUSSION, 200, ['token' => 'secret'], ['headers' => ['User-agent' => 'Custom']])->request();

        self::assertSame('Custom', $this->lastRequest()->getHeaderLine('User-Agent'));
        self::assertSame('Token secret; userId=1', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    /** @test */
    public function actsAsTheGivenUser(): void
    {
        $this->client(self::DISCUSSION, 200, ['token' => 'secret', 'userId' => 7])->request();

        self::assertSame('Token secret; userId=7', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    /** @test */
    public function clientsKeepTheirOwnCache(): void
    {
        $first = $this->client();
        $first->request();

        $second = $this->client('{"data":{"type":"tags","id":"9"}}');
        $second->request();
        self::assertNull(Client::getCache()->get(1, null, 'discussions'));

        $first->request();
        self::assertNotNull(Client::getCache()->get(1, null, 'discussions'));
        self::assertNull(Client::getCache()->get(9, null, 'tags'));
    }

    /** @test */
    public function magicPropertiesCanBeChecked(): void
    {
        $item = new Item(['type' => 'discussions', 'id' => 1, 'attributes' => ['title' => 'Foo', 'slug' => null]]);
        self::assertTrue(isset($item->title));
        self::assertFalse(isset($item->slug));
        self::assertFalse(isset($item->nope));

        $discussion = new Discussion(['title' => 'Foo']);
        self::assertFalse(isset($discussion->id));
        $discussion->id = 5;
        self::assertTrue(isset($discussion->id, $discussion->title));
        self::assertSame(5, $discussion->id);
    }

    /** @test */
    public function sortsTheLatestItemsFirst(): void
    {
        $collection = new Collection([
            ['type' => 'posts', 'id' => 1, 'attributes' => ['createdAt' => '2020-01-01T00:00:00+00:00']],
            ['type' => 'posts', 'id' => 3, 'attributes' => ['createdAt' => '2022-01-01T00:00:00+00:00']],
            ['type' => 'posts', 'id' => 2, 'attributes' => ['createdAt' => '2021-01-01T00:00:00+00:00']]
        ]);

        self::assertSame([3, 2, 1], $collection->latest()->pluck('id')->all());
        self::assertSame([3], $collection->latest('createdAt', 1)->pluck('id')->all());
    }

    /** @test */
    public function cachesForAnHour(): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::once())->method('put')->with(1, self::isInstanceOf(Item::class), 3600);

        // The cache clones the store: PHPUnit shares the expectations with the clone.
        (new Cache($store))->set(1, new Item(), 'discussions');
    }

    /**
     * @test
     * @runInSeparateProcess The class must not be already loaded.
     */
    public function createsModelsFromResources(): void
    {
        $discussion = Model::fromResource(new Item(['type' => 'discussions', 'id' => 5, 'attributes' => ['title' => 'Foo']]));

        self::assertInstanceOf(Discussion::class, $discussion);
        self::assertSame(5, $discussion->id);
        self::assertSame('Foo', $discussion->title);

        $this->expectException(InvalidArgumentException::class);
        Model::fromResource(new Item(['type' => 'unknown']));
    }

    /** @test */
    public function createsAndUpdatesModels(): void
    {
        $this->client();
        $data = ['type' => 'discussions', 'attributes' => ['title' => 'Foo'], 'relationships' => []];

        (new Discussion(['title' => 'Foo']))->save();
        $this->assertSent('POST', 'discussions', ['data' => $data]);

        (new Discussion(['id' => 5, 'title' => 'Foo']))->save();
        $this->assertSent('PATCH', 'discussions/5', ['data' => ['id' => '5'] + $data]);
    }

    /** @test */
    public function deletesModels(): void
    {
        $this->client('', 204);
        $discussion = new Discussion();
        $discussion->id = 5;

        self::assertTrue($discussion->delete());
        $this->assertSent('DELETE', 'discussions/5');

        $this->expectException(InvalidArgumentException::class);
        (new Discussion())->delete();
    }
}
