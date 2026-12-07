<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DotSeparatedSnakeCaseInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\Serialization\DefaultPayloadSerializer;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\EventSourcing\PackageBootstrap;
use Kinetis\EventSourcing\Tests\Fixtures\OrderId;
use Kinetis\EventSourcing\Tests\Fixtures\OrderNoted;
use Kinetis\EventSourcing\Tests\Fixtures\OrderPlaced;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class PackageBootstrapTest extends TestCase
{
    public function test_the_default_serializer_never_resolves_the_process_wide_payload_serializer(): void
    {
        DefaultPayloadSerializer::dangerouslyUnsetDefaultPayloadSerializer();
        $serializer = self::app()->get(MessageSerializer::class);

        $serializer->unserializePayload($serializer->serializeMessage(new Message(new OrderPlaced('o-1', 'acme'))));

        self::assertNull(
            new ReflectionProperty(DefaultPayloadSerializer::class, 'serializer')->getValue(),
            'the bound serializer reached for DefaultPayloadSerializer::resolve()',
        );
    }

    public function test_a_serializable_payload_round_trips_through_its_own_payload(): void
    {
        $serializer = self::app()->get(MessageSerializer::class);

        $serialized = $serializer->serializeMessage(new Message(new OrderNoted('fragile')));
        $message = $serializer->unserializePayload(json_decode(json_encode($serialized, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

        self::assertSame(['note' => 'FRAGILE'], $serialized['payload']);
        self::assertInstanceOf(OrderNoted::class, $message->payload());
        self::assertSame('fragile', $message->payload()->text());
    }

    public function test_an_object_mapped_payload_and_its_aggregate_id_round_trip(): void
    {
        $serializer = self::app()->get(MessageSerializer::class);

        $serialized = $serializer->serializeMessage(new Message(new OrderPlaced('o-1', 'acme'), [Header::AGGREGATE_ROOT_ID => OrderId::fromString('o-1')]));
        $message = $serializer->unserializePayload(json_decode(json_encode($serialized, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

        self::assertSame(['order_id' => 'o-1', 'customer' => 'acme'], $serialized['payload']);
        self::assertEquals(new OrderPlaced('o-1', 'acme'), $message->payload());
        self::assertEquals(OrderId::fromString('o-1'), $message->aggregateRootId());
    }

    public function test_the_decorator_stamps_the_event_type_and_the_time_of_recording(): void
    {
        $app = self::app();
        $message = $app->get(MessageDecorator::class)->decorate(new Message(new OrderPlaced('o-1', 'acme')));

        self::assertInstanceOf(DotSeparatedSnakeCaseInflector::class, $app->get(ClassNameInflector::class));
        self::assertSame('kinetis.event_sourcing.tests.fixtures.order_placed', $message->header(Header::EVENT_TYPE));
        self::assertSame(0, $message->timeOfRecording()->getOffset());
    }

    public function test_the_serializer_and_decorator_are_worker_wide(): void
    {
        $app = self::app();

        self::assertSame($app->get(MessageSerializer::class), $app->get(MessageSerializer::class));
        self::assertSame($app->get(MessageDecorator::class), $app->get(MessageDecorator::class));
    }

    private static function app(): AppScope
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->boot();

        return $app;
    }
}
