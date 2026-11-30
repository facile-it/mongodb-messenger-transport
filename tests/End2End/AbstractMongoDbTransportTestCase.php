<?php

declare(strict_types=1);

namespace Facile\MongoDbMessenger\Tests\End2End;

use Facile\MongoDbMessenger\Tests\End2End\App\FooHandler;
use Facile\MongoDbMessenger\Tests\Stubs\FooMessage;
use Facile\MongoDbMessenger\Transport\MongoDbUnresettableTransport;
use Facile\SymfonyFunctionalTestCase\WebTestCase;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Model\BSONDocument;
use MongoDB\Model\CollectionInfo;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

abstract class AbstractMongoDbTransportTestCase extends WebTestCase
{
    public static function setUpBeforeClass(): void
    {
        @unlink(self::createKernel()->getCacheDir());

        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->getMongoDb()->drop();
    }

    public function testMessageSerialization(): void
    {
        $serializer = $this->getContainer()->get('messenger.default_serializer');
        $this->assertInstanceOf(SerializerInterface::class, $serializer);
        $message = FooMessage::create();

        $decodedEnvelope = $serializer->decode(
            $serializer->encode(new Envelope($message)),
        );

        $this->assertEquals($message, $decodedEnvelope->getMessage());
    }

    public function testSendAndGet(): void
    {
        $transport = $this->getTransport();

        $envelope = $transport->send(new Envelope(FooMessage::create()));

        $stamps = $envelope->all();
        $this->assertCount(1, $stamps);
        $this->assertArrayHasKey(TransportMessageIdStamp::class, $stamps);
        $stamps = $stamps[TransportMessageIdStamp::class];
        $this->assertIsArray($stamps);
        $this->assertCount(1, $stamps);
        $stamp = current($stamps);
        $this->assertInstanceOf(TransportMessageIdStamp::class, $stamp);
        $document = $this->getMessageCollection()->findOne(['_id' => $stamp->getId()]);
        $this->assertInstanceOf(BSONDocument::class, $document);

        $fetchedEnvelope = $this->getOneEnvelope($transport);

        $this->assertEquals($envelope->getMessage(), $fetchedEnvelope->getMessage());
    }

    public function testAck(): void
    {
        $envelope = new Envelope(FooMessage::create());
        $transport = $this->getTransport();

        $transport->send($envelope);
        $this->runMessengerConsume();

        $this->assertEmpty($transport->get());
        $this->assertEmpty($this->getTransport('failed')->get());
    }

    public function testReject(): void
    {
        $envelope = new Envelope(FooMessage::createFailing());
        $transport = $this->getTransport();

        $transport->send($envelope);
        $this->runMessengerConsume();

        $this->assertEmpty($transport->get());
        $fetchedEnvelope = $this->getOneEnvelope($this->getTransport('failed'));
        $this->assertEquals($envelope->getMessage(), $fetchedEnvelope->getMessage());
        $this->assertInstanceOf(SentToFailureTransportStamp::class, $fetchedEnvelope->last(SentToFailureTransportStamp::class));
    }

    public function testSetup(): void
    {
        $database = $this->getMongoDb();
        $database->drop();

        $this->runCommandTester('messenger:setup-transports');

        $collections = iterator_to_array($database->listCollections());
        $this->assertCount(1, $collections);
        $collectionInfo = current($collections);
        $this->assertInstanceOf(CollectionInfo::class, $collectionInfo);
        $this->assertSame('messenger_messages', $collectionInfo->getName());
    }

    public function testDocumentEnhancers(): void
    {
        $envelope = new Envelope(FooMessage::createFailing());

        $this->getTransport()->send($envelope);
        $this->runMessengerConsume();

        $documents = iterator_to_array($this->getMessageCollection()->find());
        $this->assertCount(1, $documents);
        foreach ($documents as $document) {
            $this->assertInstanceOf(BSONDocument::class, $document);
            $this->assertTrue(property_exists($document, 'queueName'));
            $this->assertSame('failed', $document->queueName);
            $this->assertTrue(property_exists($document, 'foo'));
            $this->assertSame('bar', $document->foo);
            $this->assertTrue(property_exists($document, 'lastErrorMessage'));
            $this->assertSame(FooHandler::ERROR_MESSAGE, $document->lastErrorMessage);
        }
    }

    public function testDebugConfiguration(): void
    {
        // backwards compatibility for MessengerBundle < 8.2
        $bundle = Kernel::VERSION_ID < 80200 
            ? 'framework' 
            : 'messenger';
        $tester = $this->runCommandTester('debug:config', ['name' => $bundle]);

        $output = $tester->getDisplay();
        $this->assertSame(0, $tester->getStatusCode(), $output);
        $this->assertStringContainsString('messenger:', $output);
        $this->assertStringContainsString('failed', $output);
    }

    private function getMongoDb(): Database
    {
        $database = $this->getContainer()->get('mongo.connection.test_default');
        $this->assertInstanceOf(Database::class, $database);

        return $database;
    }

    private function getMessageCollection(string $collectionName = 'messenger_messages'): Collection
    {
        return $this->getMongoDb()->selectCollection($collectionName);
    }

    private function getTransport(string $name = 'default'): MongoDbUnresettableTransport
    {
        $transport = $this->getContainer()->get('messenger.transport.' . $name);
        $this->assertInstanceOf(MongoDbUnresettableTransport::class, $transport);

        return $transport;
    }

    private function getOneEnvelope(MongoDbUnresettableTransport $transport): Envelope
    {
        $envelopes = $transport->get();
        $this->assertIsArray($envelopes);

        $this->assertNotEmpty($envelopes, 'No Envelope found');
        $fetchedEnvelope = current($envelopes);
        $this->assertInstanceOf(Envelope::class, $fetchedEnvelope);

        return $fetchedEnvelope;
    }

    private function runMessengerConsume(string $transport = 'default', int $messageCount = 1): CommandTester
    {
        $command = [
            'receivers' => [$transport],
            '--limit' => $messageCount,
            '--time-limit' => $messageCount,
            '-vv' => true,
        ];

        if (BaseKernel::VERSION_ID >= 5_04_00) {
            $command['--no-reset'] = true;
        }

        return $this->runCommandTester('messenger:consume', $command);
    }
}
