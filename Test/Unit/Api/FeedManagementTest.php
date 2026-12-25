<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Api;

use DOMDocument;
use KramKit\ProductFeed\Model\Api\FeedManagement;
use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Publication\Control;
use KramKit\ProductFeed\Model\Remote\Service as Remote;
use KramKit\ProductFeed\Model\Runner;
use Laminas\Stdlib\Parameters;
use Magento\Framework\Api\AttributeTypeResolverInterface;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\SimpleDataObjectConverter;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\BackpressureEnforcerInterface;
use Magento\Framework\App\Config as AppConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Config\ScopeInterface;
use Magento\Framework\Controller\Router\Route\Factory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Json\Decoder;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Reflection\CustomAttributesProcessor;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\ExtensionAttributesProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\NameFinder;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\Cookie\CookieReaderInterface;
use Magento\Framework\Stdlib\StringUtils;
use Magento\Framework\Webapi\Authorization;
use Magento\Framework\Webapi\Backpressure\BackpressureContextFactory;
use Magento\Framework\Webapi\CustomAttributeTypeLocatorInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Request\Deserializer\Json as JsonRequest;
use Magento\Framework\Webapi\Rest\Request\DeserializerFactory;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Framework\Webapi\ServiceTypeToEntityTypeMap;
use Magento\Framework\Webapi\Validator\EntityArrayValidator\InputArraySizeLimitValue;
use Magento\Framework\Webapi\Validator\IOLimit\DefaultPageSizeSetter;
use Magento\Framework\Webapi\Validator\ServiceInputValidatorInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Webapi\Controller\Rest\InputParamsResolver;
use Magento\Webapi\Controller\Rest\ParamsOverrider;
use Magento\Webapi\Controller\Rest\RequestValidator;
use Magento\Webapi\Controller\Rest\Router;
use Magento\Webapi\Model\Config\Converter;
use Magento\Webapi\Model\ConfigInterface as WebapiConfig;
use Magento\Webapi\Model\Rest\Config;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedManagementTest extends TestCase
{
    private const ROUTE = '/V1/kramkit/feed';
    private array $grants = ['view', 'manage', 'run', 'delete', 'publish'];
    private array $profiles = [];
    private array $run;
    private Profiles $repository;
    private Runner $runner;
    private Pilot $pilot;
    private Control $control;
    private Remote $remote;
    private AuthorizationInterface $authorization;

    protected function setUp(): void
    {
        $this->profiles = [
            4 => [
                'id' => '4', 'revision' => '2', 'queued' => null, 'next_run' => null, 'published_id' => '12',
                'access_hash' => 'private-fetch-digest',
                'definition' => [
                    'name' => 'Café and footwear', 'store_id' => 3, 'format' => 'xml', 'channel' => 'google',
                    'interval_minutes' => 5, 'after_import' => 1, 'condition_confirmed' => 1, 'review_required' => 1,
                    'supplement_data' => "sku,brand\nSKU1,private-supplement",
                    'supplement_copy_data' => "sku,title\nSKU1,private-copy",
                    'listing_data' => '',
                ],
            ],
        ];
        $this->run = [
            'id' => '12', 'profile_id' => '4', 'revision' => '2', 'mode' => 'generate', 'status' => 'running',
            'started_at' => '2026-12-25 10:00:00', 'finished_at' => null,
            'summary' => [
                'counts' => ['eligible' => 7], 'codes' => ['required_field' => 3],
                'feed_hash' => 'private-checksum', 'reason' => '/var/private/example', 'samples' => ['private-sample'],
            ],
        ];
        $this->repository = $this->createStub(Profiles::class);
        $this->repository->method('page')->willReturnCallback(function (int $page, int $pageSize): array {
            $items = $this->profiles;
            krsort($items);
            return ['items' => array_slice($items, ($page - 1) * $pageSize, $pageSize), 'total' => count($items)];
        });
        $this->repository->method('get')->willReturnCallback(function (int $id): array {
            return $this->profiles[$id] ?? throw new LocalizedException(__('Feed profile not found.'));
        });
        $this->repository->method('save')->willReturnCallback(function (array $input, int $id, int $revision): int {
            $definition = (new Definition())->validate(
                $input,
                [3 => 'European store'],
                ['name' => 'Name', 'description' => 'Description', 'short_description' => 'Short description']
            );
            $id = $id ?: max(array_keys($this->profiles)) + 1;
            $this->profiles[$id] = [
                'id' => $id, 'revision' => $revision + 1, 'queued' => null,
                'published_id' => $this->profiles[$id]['published_id'] ?? null, 'next_run' => null,
                'definition' => $definition,
            ];
            return $id;
        });
        $this->repository->method('task')->willReturnCallback(function (int $id, int $revision, string $action): ?string {
            if ($this->profiles[$id]['revision'] != $revision) {
                throw new LocalizedException(__('The profile changed. Reload it before continuing.'));
            }
            if ($action === 'delete') {
                unset($this->profiles[$id]);
            } elseif ($this->profiles[$id]['queued'] !== null) {
                throw new LocalizedException(__('An operation is already queued for this profile.'));
            } else {
                $this->profiles[$id]['queued'] = $action;
            }
            return null;
        });
        $this->repository->method('run')->willReturnCallback(fn(int $id): array => $id === (int)$this->run['id']
            ? $this->run
            : throw new LocalizedException(__('Run not found.')));
        $this->repository->method('history')->willReturnCallback(function (int $id, ?int $limit = null): array {
            self::assertSame(1, $limit);
            return $id === (int)$this->run['profile_id'] ? [$this->run] : [];
        });
        $this->runner = $this->createStub(Runner::class);
        $this->runner->method('preview')->willReturn([
            'counts' => ['scanned' => 1], 'codes' => ['missing_image' => 1], 'coverage' => 0,
            'samples' => [[
                'entity_id' => 39, 'status' => 'rejected', 'sku' => 'private-sku',
                'row' => ['title' => 'private-title', 'image_link' => 'https://example.invalid/path?token=private'],
                'issues' => [['field' => 'image_link', 'message' => '/var/private/example', 'code' => 'missing_image']],
            ]],
            'output' => '<report>private feed</report>',
        ]);
        $this->pilot = $this->createStub(Pilot::class);
        $this->pilot->method('run')->willReturn([
            'status' => 'blocked', 'scope' => ['revision' => 2],
            'checks' => ['active_store_view' => true], 'blockers' => [['code' => 'publication_unapproved']],
        ]);
        $this->control = $this->createStub(Control::class);
        $this->control->method('progress')->willReturn([
            'run_id' => 12, 'phase' => 'scanning', 'processed' => 6, 'total' => 100, 'stop_requested' => false,
            'updated_at' => '2026-12-25 10:01:00', 'artifact' => '/var/private/example',
        ]);
        $this->control->method('stop')->willReturnCallback(static fn(int $id, int $runId): bool => $id === 4 && $runId === 12);
        $this->remote = $this->createStub(Remote::class);
        $this->authorization = $this->createStub(AuthorizationInterface::class);
        $this->authorization->method('isAllowed')->willReturnCallback(
            fn(string $resource): bool => in_array(substr($resource, strlen('KramKit_ProductFeed::')), $this->grants, true)
                && str_starts_with($resource, 'KramKit_ProductFeed::')
        );
    }

    public function testReadRoutesUseMagentoRoutingAndSerialization(): void
    {
        $profiles = $this->request('GET', '/profiles', [], ['page_size' => '1']);
        self::assertSame(1, $profiles['total_count']);
        self::assertSame(1, $profiles['page_size']);
        self::assertSame(4, $profiles['items'][0]['id']);
        self::assertSame('Café and footwear', $profiles['items'][0]['name']);
        self::assertArrayNotHasKey('definition_json', $profiles['items'][0]);
        self::assertSame([], $this->request('GET', '/profiles', [], ['page' => '2', 'page_size' => '1'])['items']);

        $profile = $this->request('GET', '/profiles/4', [], ['id' => '9']);
        self::assertSame(4, $profile['id']);
        $definition = json_decode($profile['definition_json'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(3, $definition['store_id']);
        self::assertArrayNotHasKey('supplement_data', $definition);
        self::assertArrayNotHasKey('supplement_copy_data', $definition);
        self::assertArrayNotHasKey('listing_data', $definition);
        self::assertStringNotContainsString('private-', json_encode($profile, JSON_THROW_ON_ERROR));

        $first = $this->request('GET', '/templates', [], ['page_size' => '1']);
        $second = $this->request('GET', '/templates', [], ['page' => '2', 'page_size' => '1']);
        self::assertGreaterThan(100, $first['total_count']);
        self::assertLessThan(0, strcmp($first['items'][0]['code'], $second['items'][0]['code']));
        self::assertIsArray($first['items'][0]['direct_formats']);
    }

    public function testCreateUpdateDuplicateAndDeleteThroughNativeRequestProcessors(): void
    {
        $definition = ['name' => 'Chaussures', 'store_id' => 3, 'mapping' => ['brand' => '=Atelier']];
        $create = $this->request('POST', '/profiles', ['definition_json' => json_encode($definition, JSON_THROW_ON_ERROR)]);
        self::assertSame(['profile_id' => 5, 'revision' => 1, 'status' => 'created'], $create);

        $update = $this->request('PUT', '/profiles/5', [
            'id' => 4, 'revision' => 1,
            'definitionJson' => json_encode(['name' => 'Calçados'] + $definition, JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(['profile_id' => 5, 'revision' => 2, 'status' => 'updated'], $update);
        self::assertSame('Calçados', $this->profiles[5]['definition']['name']);

        $copy = $this->request('POST', '/profiles/4/duplicate', ['id' => 5, 'revision' => 2, 'name' => 'Sample copy']);
        $copied = $this->profiles[$copy['profile_id']]['definition'];
        self::assertSame(0, $copied['interval_minutes']);
        self::assertSame(0, $copied['after_import']);
        self::assertSame(0, $copied['condition_confirmed']);
        self::assertSame(1, $copied['review_required']);
        self::assertSame('', $copied['supplement_copy_data']);

        $delete = $this->request('DELETE', '/profiles/5', [], ['confirmation' => 'DELETE', 'revision' => '2']);
        self::assertSame('deleted', $delete['status']);
        $this->expectException(NoSuchEntityException::class);
        $this->request('GET', '/profiles/5');
    }

    public function testEquivalentStoreAndChannelKeepPrivateRows(): void
    {
        $old = $this->profiles[4]['definition']['supplement_data'];
        $this->request('PUT', '/profiles/4', [
            'revision' => 2,
            'definition_json' => '{"name":"Example","store_id":"03","channel":" google ","review_required":1}',
        ]);
        self::assertSame($old, $this->profiles[4]['definition']['supplement_data']);
    }

    public function testMutationWithStaleRevisionOrMissingConfirmationIsRejected(): void
    {
        try {
            $this->request('DELETE', '/profiles/4', [], ['confirmation' => 'delete', 'revision' => '2']);
            self::fail('Deletion accepted a mismatched confirmation.');
        } catch (InputException $e) {
            self::assertStringContainsString('DELETE', $e->getMessage());
        }
        try {
            $this->request('DELETE', '/profiles/4', [], ['confirmation' => 'DELETE', 'revision' => '1']);
            self::fail('Deletion accepted a stale revision.');
        } catch (WebapiException $e) {
            self::assertSame(409, $e->getHttpCode());
        }
        self::assertArrayHasKey(4, $this->profiles);

        $this->expectException(InputException::class);
        $this->request('POST', '/profiles/4/queue', ['revision' => 2.5, 'action' => 'generate']);
    }

    public function testRejectsUnvalidatedDefinitionsAndDoesNotEchoIndicatedSource(): void
    {
        try {
            $this->request('POST', '/profiles', ['definition_json' => '{"mapping":["test"]}']);
            self::fail('A list was accepted as a mapping.');
        } catch (InputException $e) {
            self::assertStringContainsString('mapping object', $e->getMessage());
        }

        try {
            $this->request('POST', '/profiles', [
                'definition_json' => '{"name":"Sample","store_id":3,"mapping":{"brand":"private-source"}}',
            ]);
            self::fail('An invalid native mapping source was accepted.');
        } catch (InputException $e) {
            self::assertStringNotContainsString('private-source', $e->getMessage());
        }

        try {
            $this->request('POST', '/profiles', [
                'definition_json' => '{"name":"Sample","store_id":3,"supplement_copy_data":"private-copy"}',
            ]);
            self::fail('The API bypassed the approved copy workflow.');
        } catch (InputException $e) {
            self::assertStringContainsString('copy review', $e->getMessage());
        }

        self::assertSame([4], array_keys($this->profiles));
    }

    public function testRequiresEveryNativeAclAndDoesNotAllowApprovalDowngrade(): void
    {
        $this->grants = [];
        try {
            $this->request('GET', '/profiles');
            self::fail('The list endpoint accepted a request without the view ACL.');
        } catch (AuthorizationException) {
            self::assertSame([4], array_keys($this->profiles));
        }
        $this->grants = ['view', 'manage'];
        try {
            $this->request('POST', '/profiles/4/delivery', ['revision' => 2, 'run_id' => 12,
                'connection' => 'sample', 'confirmation' => 'DELIVER']);
            self::fail('Delivery accepted a role without publish permission.');
        } catch (AuthorizationException) {
            self::assertSame([4], array_keys($this->profiles));
        }
        $this->expectException(AuthorizationException::class);
        $this->request('PUT', '/profiles/4', [
            'revision' => 2, 'definition_json' => '{"name":"Sample","store_id":3,"review_required":0}',
        ]);
    }

    public function testRequiresHttps(): void
    {
        $this->expectException(WebapiException::class);
        $this->expectExceptionMessage('Operation allowed only in HTTPS');
        $this->request('GET', '/profiles', [], [], false);
    }

    public function testQueueStatusStopPreviewAndVerification(): void
    {
        $queue = $this->request('POST', '/profiles/4/queue', ['revision' => 2, 'action' => 'audit']);
        self::assertSame('queued', $queue['status']);
        $status = $this->request('GET', '/profiles/4/status');
        $details = json_decode($status['details_json'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('audit', $details['queued']);
        self::assertSame(12, $details['published_run_id']);
        self::assertSame(6, $details['progress']['processed']);
        self::assertSame(['eligible' => 7], $details['latest_run']['counts']);
        self::assertStringNotContainsString('private', $status['details_json']);

        $stop = $this->request('POST', '/profiles/4/stop', ['revision' => 2, 'run_id' => 12]);
        self::assertSame('stop_requested', $stop['status']);
        $preview = $this->request('POST', '/profiles/4/preview', ['revision' => 2, 'sku' => 'Example']);
        self::assertStringNotContainsString('private', $preview['details_json']);
        $detail = json_decode($preview['details_json'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['title', 'image_link'], $detail['samples'][0]['fields']);
        self::assertSame(['missing_image' => 1], $detail['issue_counts']);

        $verification = $this->request('GET', '/profiles/4/verification');
        self::assertSame('blocked', $verification['status']);
        self::assertStringContainsString('publication_unapproved', $verification['details_json']);
    }

    public function testDeliveryUsesApprovedNativeServiceAndShowsOnlyStatus(): void
    {
        $this->remote = $this->createMock(Remote::class);
        $this->remote->expects(self::once())->method('syncApproved')->with(4, 'sample', 2, 12)->willReturn([
            'state' => 'ready', 'uploaded_run_id' => 12, 'counts' => [],
            'token' => 'private-token', 'path' => '/var/private/example', 'errors' => ['provider-private'],
        ]);
        try {
            $this->request('POST', '/profiles/4/delivery', ['revision' => 2, 'run_id' => 11,
                'connection' => 'sample', 'confirmation' => 'DELIVER']);
            self::fail('Delivery accepted a publication other than the current run.');
        } catch (WebapiException $e) {
            self::assertSame(409, $e->getHttpCode());
        }
        $result = $this->request('POST', '/profiles/4/delivery', ['revision' => 2, 'run_id' => 12,
            'connection' => 'sample', 'confirmation' => 'DELIVER']);
        self::assertSame('ready', $result['status']);
        self::assertStringNotContainsString('private', $result['details_json']);
        self::assertStringContainsString('"uploaded_run_id":12', $result['details_json']);
    }

    private function request(string $method, string $path, array $body = [], array $query = [], bool $secure = true): array
    {
        $serializer = new Json();
        $deserializer = new JsonRequest($this->createStub(Decoder::class), $this->createStub(State::class), $serializer);
        $appConfig = $this->createStub(AppConfig::class);
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(static fn(string $class): object => match ($class) {
            SerializerInterface::class => $serializer,
            NameFinder::class => new NameFinder(),
            JsonRequest::class => $deserializer,
            AppConfig::class => $appConfig,
            default => throw new \LogicException('Unexpected object manager dependency ' . $class),
        });
        $objectManager->method('create')->willReturnCallback(static fn(string $class, array $args): object => new $class(...$args));
        ObjectManager::setInstance($objectManager);

        $request = new Request(
            $this->createStub(CookieReaderInterface::class), new StringUtils(), $this->createStub(AreaList::class),
            $this->createStub(ScopeInterface::class),
            new DeserializerFactory($objectManager, [['type' => 'application/json', 'model' => JsonRequest::class]]),
        );
        $request->setServer(new Parameters(['HTTPS' => $secure ? 'on' : 'off']));
        $request->setPathInfo(self::ROUTE . $path);
        $request->setMethod($method);
        $request->setQuery(new Parameters($query));
        $request->getHeaders()->addHeaderLine('Content-Type', 'application/json');
        $request->setContent($body ? $serializer->serialize($body) : '');

        $config = $this->createStub(WebapiConfig::class);
        $config->method('getServices')->willReturn($this->routeConfiguration());
        $router = new Router(new Config($config, new Factory($objectManager)));
        $types = new TypeProcessor();
        $namer = new FieldNamer();
        $attributeTypes = $this->createStub(AttributeTypeResolverInterface::class);
        $cache = $this->createStub(FrontendInterface::class);
        $cache->method('load')->willReturn(false);
        $methods = new MethodsMap($cache, $types, $attributeTypes, $namer);

        $dataProcessor = new DataObjectProcessor(
            $methods, new TypeCaster($serializer), $namer, $this->createStub(CustomAttributesProcessor::class),
            $this->createStub(ExtensionAttributesProcessor::class)
        );

        $resolver = new InputParamsResolver(
            $request,
            new ParamsOverrider([], new SimpleDataObjectConverter($dataProcessor)),
            new ServiceInputProcessor(
                $types,
                $objectManager,
                new AttributeValueFactory($objectManager),
                $this->createStub(CustomAttributeTypeLocatorInterface::class),
                $methods,
                new ServiceTypeToEntityTypeMap([]),
                $this->createStub(ConfigInterface::class),
                [],
                $this->createStub(ServiceInputValidatorInterface::class),
                20,
                $this->createStub(DefaultPageSizeSetter::class)
            ),
            $router,
            new RequestValidator(
                $request, $router, $this->createStub(StoreManagerInterface::class),
                new Authorization($this->authorization),
                $this->createStub(BackpressureContextFactory::class),
                $this->createStub(BackpressureEnforcerInterface::class)
            ),
            $methods,
            $this->createStub(InputArraySizeLimitValue::class)
        );
        $args = $resolver->resolve();
        $route = $resolver->getRoute();
        $service = new FeedManagement(
            $this->repository, $this->runner, $this->pilot, $this->control, $this->remote, $this->authorization
        );
        $result = $service->{$route->getServiceMethod()}(...$args);
        return (new ServiceOutputProcessor($dataProcessor, $methods, $types))->process(
            $result,
            $route->getServiceClass(),
            $route->getServiceMethod()
        );
    }

    private function routeConfiguration(): array
    {
        $xml = new DOMDocument();
        self::assertTrue($xml->load(dirname(__DIR__, 3) . '/etc/webapi.xml', LIBXML_NONET));
        $webapi = dirname((new \ReflectionClass(Converter::class))->getFileName(), 3) . '/etc';
        $schema = str_replace(
            'urn:magento:module:Magento_Webapi:etc/webapi_base.xsd',
            $webapi . '/webapi_base.xsd',
            file_get_contents($webapi . '/webapi.xsd')
        );
        self::assertTrue($xml->schemaValidateSource($schema));
        return (new Converter())->convert($xml);
    }
}
