<?php

namespace Omeka\Job {
    abstract class AbstractJob
    {
        protected $job;
        protected $serviceLocator;

        public function getArg($name, $default = null)
        {
            $args = $this->job->getArgs();
            return array_key_exists($name, $args) ? $args[$name] : $default;
        }

        public function getServiceLocator()
        {
            return $this->serviceLocator;
        }

        public function shouldStop()
        {
            return false;
        }
    }
}

namespace {
    require __DIR__ . '/../src/Job/Import.php';

    set_error_handler(function ($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    class Response
    {
        private $body;
        private $status;
        private $next;
        private $headers;

        public function __construct($body, $status = 200, $next = false, $headers = [])
        {
            $this->body = $body;
            $this->status = $status;
            $this->next = $next;
            $this->headers = $headers;
        }

        public function getBody() { return $this->body; }
        public function isOK() { return $this->status === 200; }
        public function getStatusCode() { return $this->status; }
        public function getHeaders() { return $this; }
        public function get($name)
        {
            if ($name === 'Link') {
                return new Header($this->next ? '<example>; rel="next"' : '');
            }
            return array_key_exists($name, $this->headers) ? new Header($this->headers[$name]) : false;
        }
        public function getContent() { return $this->body; }
    }

    class Header
    {
        private $value;
        public function __construct($value) { $this->value = $value; }
        public function getFieldValue() { return $this->value; }
        public function toString() { return (string) $this->value; }
    }

    class Resource
    {
        public $requests = [];
        private $pages;

        public function __construct($pages) { $this->pages = $pages; }

        public function get($id, array $params)
        {
            $this->requests[] = $params;
            $page = $params['page'];
            if (!array_key_exists($page, $this->pages)) {
                throw new \RuntimeException("Unexpected page $page");
            }
            $response = $this->pages[$page];
            if ($response instanceof \Exception) {
                throw $response;
            }
            return $response;
        }
    }

    class Api
    {
        public $creates = [];
        public $updates = [];
        public $batches = [];

        public function create($resource, $data)
        {
            $this->creates[] = [$resource, $data];
            return new Response(new Reference(count($this->creates)));
        }

        public function update($resource, $id, $data)
        {
            $this->updates[] = [$resource, $id, $data];
            return new Response(null);
        }

        public function batchCreate($resource, $data, $query = [], $options = [])
        {
            $this->batches[] = [$resource, $data];
            return new Response([]);
        }
    }

    class EndlessResource
    {
        public $count = 0;

        public function get($id, array $params)
        {
            ++$this->count;
            return jsonResponse([fileFixture($params['page'])]);
        }
    }

    class Reference
    {
        private $id;
        public function __construct($id) { $this->id = $id; }
        public function id() { return $this->id; }
    }

    class CollectionImportRecord extends Reference
    {
        public function itemSet() { return new Reference(42); }
    }

    class Job
    {
        private $args;
        public function __construct($args) { $this->args = $args; }
        public function getArgs() { return $this->args; }
        public function getId() { return 1; }
    }

    class Locator
    {
        public function get($name)
        {
            return $name === 'Config' ? [] : new \stdClass();
        }
    }

    class Logger
    {
        public function info($message) {}
        public function err($message) { throw new \RuntimeException($message); }
    }

    class TestImport extends \Omeka2Importer\Job\Import
    {
        public $stopAfterFileRequests;
        public $existingCollection;

        public function __construct($client, $api, $args = [])
        {
            $this->client = $client;
            $this->api = $api;
            $this->job = new Job($args);
            $this->serviceLocator = new Locator();
            $this->logger = new Logger();
            $this->elementMap = [5 => [17]];
            $this->htmlElementMap = [];
            $this->typeMap = [];
            $this->templateMap = [];
            $this->collectionItemSetMap = [];
            $this->tagPropertyId = 19;
            $this->importRecordId = 1;
            $this->addedCount = 0;
            $this->updatedCount = 0;
        }

        public function media($item) { return $this->buildMediaJson($item); }
        public function resource($item) { return $this->buildResourceJson($item); }
        public function items() { return $this->importItems(); }
        public function collections() { return $this->importCollections(); }
        public function setHtmlElementMap($map) { $this->htmlElementMap = $map; }
        public function shouldStop()
        {
            return $this->stopAfterFileRequests !== null
                && isset($this->client->files->requests)
                && count($this->client->files->requests) >= $this->stopAfterFileRequests;
        }
        protected function importRecord($id, $type = 'item')
        {
            return $type === 'collection' && $this->existingCollection ? $this->existingCollection : false;
        }
    }

    class PagingImport extends TestImport
    {
        public $createdItems = [];

        protected function buildResourceJson($data, $options = [])
        {
            return ['remote_id' => $data['id'], 'o:is_public' => $data['public']];
        }

        protected function createItems($items)
        {
            $this->createdItems[] = $items;
        }
    }

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function jsonResponse($data, $next = false, $headers = [])
    {
        return new Response(json_encode($data), 200, $next, $headers);
    }

    function fileFixture($id)
    {
        return [
            'id' => $id,
            'item' => ['id' => 7],
            'original_filename' => "file-$id.txt",
            'file_urls' => ['original' => "https://example.test/file-$id.txt"],
            'element_texts' => [[
                'html' => false,
                'text' => "<b>Metadata $id</b>",
                'element' => ['id' => 5],
                'element_set' => ['id' => 1],
            ]],
            'tags' => [['name' => "tag-$id"]],
        ];
    }

    function filePages($count, $pageSize)
    {
        $files = [];
        for ($i = 1; $i <= $count; ++$i) {
            $files[] = fileFixture($i);
        }
        $pages = [];
        foreach (array_chunk($files, $pageSize) as $chunk) {
            $pages[] = jsonResponse($chunk);
        }
        $pages[] = jsonResponse([]);
        return array_combine(range(1, count($pages)), $pages);
    }

    function runner($pages, $args = [])
    {
        $client = new \stdClass();
        $client->files = new Resource($pages);
        return [new TestImport($client, new Api(), $args), $client->files];
    }

    function expectFailure($pages, $text)
    {
        list($import, $files) = runner($pages);
        try {
            $import->media(['id' => 7]);
        } catch (\RuntimeException $e) {
            check(strpos($e->getMessage(), $text) !== false, "Unexpected failure: " . $e->getMessage());
            check(count($files->requests) <= count($pages), 'Failure did not stop pagination');
            return;
        }
        throw new \RuntimeException("Expected failure containing $text");
    }

    foreach ([0, 1, 49, 50, 51, 82, 121] as $count) {
        list($import, $files) = runner(filePages($count, 50), ['perPage' => 50]);
        $media = $import->media(['id' => 7])['o:media'];
        check(count($media) === $count, "Incorrect media count for $count files");
        check(count($files->requests) === (int) ceil($count / 50) + 1, "Missing terminal page for $count files");
        foreach ($files->requests as $index => $params) {
            check($params === ['item' => 7, 'per_page' => 50, 'page' => $index + 1], 'Incorrect file query');
        }
        foreach ($media as $index => $file) {
            $id = $index + 1;
            check($file === [
                'o:ingester' => 'url',
                'o:source' => "file-$id.txt",
                'ingest_url' => "https://example.test/file-$id.txt",
                0 => [['@value' => "Metadata $id", 'property_id' => 17, 'type' => 'literal']],
                1 => [['@value' => "tag-$id", 'property_id' => 19, 'type' => 'literal']],
            ], "Incorrect ordering or metadata for file $id");
        }
    }

    list($import, $files) = runner(filePages(51, 7), ['perPage' => 50]);
    check(count($import->media(['id' => 7])['o:media']) === 51, 'Server-enforced page size was not handled');
    check(count($files->requests) === 9, 'Server-enforced page size stopped early');

    $first = fileFixture(1);
    expectFailure([1 => jsonResponse([$first]), 2 => jsonResponse([$first])], 'duplicate file ID');
    expectFailure([1 => jsonResponse([$first, $first])], 'duplicate file ID');
    $duplicate = fileFixture('01');
    expectFailure([1 => jsonResponse([$first]), 2 => jsonResponse([$duplicate])], 'duplicate file ID');
    expectFailure([1 => jsonResponse([$first]), 2 => new Response('failure', 503)], 'HTTP 503');
    expectFailure([1 => jsonResponse([$first]), 2 => new \RuntimeException('network failure')], 'page 2');
    foreach (['', '{', '{}', 'null', '[null]', '[{"id":2}]'] as $body) {
        expectFailure([1 => jsonResponse([$first]), 2 => new Response($body)], 'Invalid');
    }
    $invalidMetadata = fileFixture(2);
    $invalidMetadata['element_texts'] = [['text' => 'incomplete']];
    expectFailure([1 => jsonResponse([$first]), 2 => jsonResponse([$invalidMetadata])], 'Invalid file metadata');

    foreach ([
        ['missing owner', function (&$file) { unset($file['item']); }],
        ['missing owner ID', function (&$file) { $file['item'] = []; }],
        ['malformed owner ID', function (&$file) { $file['item'] = ['id' => 'not-an-ID']; }],
        ['contradictory owner ID', function (&$file) { $file['item'] = ['id' => 8]; }],
    ] as $case) {
        $invalidOwner = fileFixture(2);
        $case[1]($invalidOwner);
        expectFailure([1 => jsonResponse([$invalidOwner])], 'file ownership metadata');
    }

    expectFailure([
        1 => jsonResponse([$first], false, ['Omeka-Total-Results' => '2']),
        2 => jsonResponse([], false, ['Omeka-Total-Results' => '2']),
    ], 'received 1 of at least 2 files');
    expectFailure([
        1 => jsonResponse([$first], false, ['Omeka-Total-Results' => 'unknown']),
    ], 'Invalid file pagination total');
    list($import, $files) = runner([
        1 => jsonResponse([$first], false, ['Omeka-Total-Results' => '1']),
        2 => jsonResponse([], false, ['Omeka-Total-Results' => '1']),
    ]);
    check(count($import->media(['id' => 7])['o:media']) === 1, 'Valid pagination total changed file results');
    check(count($files->requests) === 2, 'Valid total did not preserve terminal-page behavior');

    expectFailure([
        1 => jsonResponse([$first], false, ['Omeka-Total-Results' => '3']),
        2 => jsonResponse([fileFixture(2)], false, ['Omeka-Total-Results' => '1']),
        3 => jsonResponse([]),
    ], 'received 2 of at least 3 files');
    expectFailure([
        1 => jsonResponse([$first], false, ['Omeka-Total-Results' => '1']),
        2 => jsonResponse([fileFixture(2)], false, ['Omeka-Total-Results' => '3']),
        3 => jsonResponse([], false, ['Omeka-Total-Results' => '0']),
    ], 'received 2 of at least 3 files');
    list($import) = runner([
        1 => jsonResponse([$first], false, ['Omeka-Total-Results' => '0']),
        2 => jsonResponse([fileFixture(2)], false, ['Omeka-Total-Results' => '1']),
        3 => jsonResponse([], false, ['Omeka-Total-Results' => '2']),
    ]);
    check(count($import->media(['id' => 7])['o:media']) === 2, 'Low totals discarded retrieved files');

    $identicalA = fileFixture(1);
    $identicalB = $identicalA;
    $identicalA['authentication'] = $identicalB['authentication'] = md5('identical file contents');
    $identicalB['id'] = 2;
    $client = new \stdClass();
    $client->items = new Resource([1 => jsonResponse([['id' => 7, 'public' => true, 'element_texts' => []]])]);
    $client->files = new Resource([1 => jsonResponse([$identicalA]), 2 => jsonResponse([$identicalB]), 3 => jsonResponse([])]);
    $api = new Api();
    $import = new TestImport($client, $api);
    $import->items();
    $identicalMedia = $api->batches[0][1][7]['o:media'];
    check(count($identicalMedia) === 2 && $identicalMedia[0] === $identicalMedia[1], 'Distinct file IDs with identical filename and contents were deduplicated');

    $stringOwner = fileFixture(1);
    $stringOwner['item'] = ['id' => '007', 'url' => 'https://example.test/api/items/7', 'resource' => 'items'];
    list($import) = runner([1 => jsonResponse([$stringOwner]), 2 => jsonResponse([])]);
    check(count($import->media(['id' => 7])['o:media']) === 1, 'Valid Classic ownership representation was rejected');

    $filtered = fileFixture(1);
    unset($filtered['element_texts'][0]['html']);
    list($import) = runner([1 => jsonResponse([$filtered]), 2 => jsonResponse([])]);
    check(count($import->media(['id' => 7])['o:media']) === 1, 'Filtered Classic metadata was rejected');

    $client = new \stdClass();
    $client->files = new EndlessResource();
    $import = new TestImport($client, new Api());
    try {
        $import->media(['id' => 7]);
        throw new \RuntimeException('Endless pagination did not fail');
    } catch (\RuntimeException $e) {
        check(strpos($e->getMessage(), 'pagination limit') !== false, 'Unexpected pagination limit failure');
    }
    check($client->files->count === 10000, 'Pagination limit was not enforced');

    $client = new \stdClass();
    $client->files = new EndlessResource();
    $import = new TestImport($client, new Api(), ['filePageLimit' => 2]);
    try {
        $import->media(['id' => 7]);
        throw new \RuntimeException('Configured pagination limit did not fail');
    } catch (\RuntimeException $e) {
        check(strpos($e->getMessage(), 'limit of 2 pages') !== false, 'Configured page request budget was ignored');
    }
    check($client->files->count === 2, 'Configured page request budget was exceeded');

    list($import, $files) = runner([1 => jsonResponse([])], ['filePageLimit' => 1]);
    check($import->media(['id' => 7])['o:media'] === [] && count($files->requests) === 1, 'Empty last permitted request should succeed');
    list($import, $files) = runner(filePages(1, 50), ['filePageLimit' => 2]);
    check(count($import->media(['id' => 7])['o:media']) === 1 && count($files->requests) === 2, 'Terminal request at budget boundary should succeed');
    list($import, $files) = runner([1 => jsonResponse([$first]), 2 => jsonResponse([])], ['filePageLimit' => 1]);
    try {
        $import->media(['id' => 7]);
        throw new \RuntimeException('Nonempty last permitted request should fail');
    } catch (\RuntimeException $e) {
        check(strpos($e->getMessage(), 'pagination limit') !== false, 'Unexpected boundary failure');
    }
    check(count($files->requests) === 1, 'Terminal request exceeded the request budget');

    list($import) = runner(filePages(1, 50));
    $item = ['id' => 7, 'public' => false, 'element_texts' => []];
    $itemJson = $import->resource($item);
    check($itemJson['o:is_public'] === false && count($itemJson['o:media']) === 1, 'Item visibility or media changed');

    $client = new \stdClass();
    $client->items = new Resource([1 => jsonResponse([$item])]);
    $client->files = new Resource([1 => jsonResponse([$first]), 2 => new Response('failure', 500)]);
    $api = new Api();
    $import = new TestImport($client, $api);
    try {
        $import->items();
        throw new \RuntimeException('Failed file page did not abort item import');
    } catch (\RuntimeException $e) {
        check(strpos($e->getMessage(), 'HTTP 500') !== false, 'Unexpected item import failure');
    }
    check($api->batches === [], 'Incomplete item was created after file page failure');

    $client = new \stdClass();
    $client->items = new Resource([1 => jsonResponse([$item])]);
    $client->files = new Resource([
        1 => jsonResponse([fileFixture(1)]),
        2 => jsonResponse([]),
    ]);
    $api = new Api();
    $import = new TestImport($client, $api);
    $import->stopAfterFileRequests = 1;
    $import->items();
    check(count($client->files->requests) === 1, 'Cancelled file pagination continued requesting pages');
    check($api->batches === [] && $api->creates === [] && $api->updates === [], 'Cancelled incomplete item was written');

    $client = new \stdClass();
    $client->items = new Resource([
        1 => jsonResponse([['id' => 1, 'public' => true]], true),
        2 => jsonResponse([['id' => 2, 'public' => false]]),
    ]);
    $client->collections = new Resource([
        1 => jsonResponse([['id' => 3, 'public' => true]], true),
        2 => jsonResponse([['id' => 4, 'public' => false]]),
    ]);
    $api = new Api();
    $import = new PagingImport($client, $api, ['perPage' => 1]);
    $import->collections();
    $import->items();
    check($client->items->requests === [['per_page' => 1, 'page' => 1], ['per_page' => 1, 'page' => 2]], 'Item pagination changed');
    check($client->collections->requests === [['per_page' => 1, 'page' => 1], ['per_page' => 1, 'page' => 2]], 'Collection pagination changed');
    check(array_keys($import->createdItems[0]) === [1] && array_keys($import->createdItems[1]) === [2], 'Item pages were not imported in order');
    check(count($api->creates) === 4 && $api->creates[0][1]['remote_id'] === 3 && $api->creates[2][1]['remote_id'] === 4, 'Collection pages were not imported in order');

    $collection = [
        'id' => 7,
        'public' => false,
        'element_texts' => [[
            'html' => false,
            'text' => '<b>Collection title</b>',
            'element' => ['id' => 5, 'name' => 'Title'],
            'element_set' => ['id' => 1],
        ]],
        'tags' => [['name' => 'collection tag']],
    ];
    foreach ([false, true] as $update) {
        $client = new \stdClass();
        $client->collections = new Resource([1 => jsonResponse([$collection])]);
        $client->files = new Resource([1 => jsonResponse([])]);
        $api = new Api();
        $import = new TestImport($client, $api, ['update' => $update]);
        if ($update) {
            $import->existingCollection = new CollectionImportRecord(9);
        }
        $import->collections();
        $expected = [
            'remote_id' => 7,
            'o:item_set' => [],
            'o:is_public' => false,
            'o:resource_class' => ['o:id' => null],
            'o:resource_template' => ['o:id' => null],
            0 => [['@value' => 'Collection title', 'property_id' => 17, 'type' => 'literal']],
            1 => [['@value' => 'collection tag', 'property_id' => 19, 'type' => 'literal']],
            'o:media' => [],
        ];
        if ($update) {
            check(count($api->updates) === 2 && $api->updates[1] === ['item_sets', 42, $expected], 'Collection update or metadata changed');
        } else {
            check(count($api->creates) === 2 && $api->creates[0] === ['item_sets', $expected], 'Collection creation or metadata changed');
        }
        check($client->files->requests === [['item' => 7, 'page' => 1]], 'Existing collection file lookup changed');
    }

    $client = new \stdClass();
    $client->collections = new Resource([1 => jsonResponse([$collection])]);
    $client->files = new Resource([1 => jsonResponse([$first]), 2 => new Response('failure', 500)]);
    $api = new Api();
    $import = new TestImport($client, $api);
    try {
        $import->collections();
        throw new \RuntimeException('Failed collection file page did not abort');
    } catch (\RuntimeException $e) {
        check(strpos($e->getMessage(), 'HTTP 500') !== false, 'Unexpected collection file failure');
    }
    check($api->creates === [] && $api->updates === [], 'Collection was written after its file lookup failed');

    $item = $collection;
    $item['element_texts'][] = [
        'html' => true,
        'text' => '<p>Rich text</p>',
        'element' => ['id' => 6, 'name' => 'Description'],
        'element_set' => ['id' => 1],
    ];
    list($import) = runner([1 => jsonResponse([$first]), 2 => jsonResponse([])]);
    $import->setHtmlElementMap([6 => true]);
    $converted = $import->resource($item);
    check($converted[0] === [['@value' => 'Collection title', 'property_id' => 17, 'type' => 'literal']]
        && $converted[1] === [['@value' => 'collection tag', 'property_id' => 19, 'type' => 'literal']]
        && $converted['o:media'][1] === ['o:ingester' => 'html', 'o:source' => 'Description', 'data' => ['html' => '<p>Rich text</p>']],
        'Item property, tag, or HTML metadata conversion changed');

    echo "Pagination regression tests passed.\n";
}
