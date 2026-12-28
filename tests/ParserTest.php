<?php

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Teamup\Webhook\Attributes\PayloadItem;
use Teamup\Webhook\Exceptions\InvalidSignatureException;
use Teamup\Webhook\Hydrator;
use Teamup\Webhook\Parser;
use Teamup\Webhook\Payload\Payload;
use Teamup\Webhook\Trigger;

#[CoversClass(Parser::class)]
#[CoversClass(Hydrator::class)]
final class ParserTest extends TestCase
{
    private const SECRET = '6xMtKaczFwpJoyv43KxaXSEjg2jN1Fut9uEY7xv3NKgmn5HU8qNCfBDhVruwZsuDUytaR8L8yDZP6nfPpnLw5d8ffniRKfqGnN3hNuGvMZRf7PTNVuorCcVuY62b58qG';
    private const SIGNATURE = '4ef624acedb83c1bde128eddbaec248e2b0eddc0bf8587d240d351e121a7dabd';

    public function testSimpleParse(): void
    {
        $content = file_get_contents(__DIR__.'/data/payload.json');
        $this->assertJson($content);

        $parser = new Parser(self::SECRET);
        $payload = $parser->parse($content);
        $this->assertEquals(Payload::class, $payload::class);
        $this->assertCount(2, $payload->dispatch);
    }

    #[DataProvider('missingFields')]
    public function testMissingNonNullableField(string $field): void
    {
        $content = json_decode(file_get_contents(__DIR__.'/data/payload.json'), true);
        unset($content['dispatch'][0]['event'][$field]);

        $parser = new Parser(self::SECRET);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($field);
        $parser->parse(json_encode($content));
    }

    public static function missingFields(): array
    {
        return [
            'scalar' => ['subcalendar_id'],
            'object' => ['notes'],
            'array' => ['subcalendar_ids'],
        ];
    }

    public function testMissingOptionalFields(): void
    {
        $content = json_decode(file_get_contents(__DIR__.'/data/payload.json'), true);
        unset(
            $content['dispatch'][0]['event']['series_id'],
            $content['dispatch'][0]['event']['ristart_dt'],
            $content['dispatch'][0]['event']['custom'],
        );

        $payload = (new Parser(self::SECRET))->parse(json_encode($content));
        $event = $payload->dispatch[0]->data;
        $this->assertNull($event->seriesId);
        $this->assertNull($event->ristartDt);
        $this->assertNull($event->custom);
    }

    public function testMissingFieldsKeepDefaults(): void
    {
        $target = new class {
            #[PayloadItem]
            public int $count = 42;

            #[PayloadItem(type: 'integer')]
            public array $items = [1, 2];

            #[PayloadItem]
            public ?DateTimeImmutable $createdAt = null;
        };

        $result = (new Hydrator())->hydrate([], $target);
        $this->assertSame(42, $result->count);
        $this->assertSame([1, 2], $result->items);
        $this->assertNull($result->createdAt);
    }

    public function testExplicitlyRequiredFieldDoesNotUseDefault(): void
    {
        $target = new class {
            #[PayloadItem(required: true)]
            public string $name = 'default';
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('name');
        (new Hydrator())->hydrate([], $target);
    }

    public function testUnknownTrigger(): void
    {
        $content = json_decode(file_get_contents(__DIR__.'/data/payload.json'), true);
        $content['dispatch'][0]['trigger'] = 'event.unknown';

        $parser = new Parser(self::SECRET);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/event\.unknown.*' . preg_quote(Trigger::class, '/') . '/');
        $parser->parse(json_encode($content));
    }

    public function testSignatureIntegrity(): void
    {
        $content = file_get_contents(__DIR__.'/data/payload.json');
        $this->assertJson($content);
        $parser = new Parser(self::SECRET);

        $parser->verifyIntegrity($content, self::SIGNATURE);

        $this->expectException(InvalidSignatureException::class);
        $parser->verifyIntegrity($content, 'invalid-signature');
        $parser->verifyIntegrity($content, self::SIGNATURE . '0');
    }

    public function testExtract(): void
    {
        $content = file_get_contents(__DIR__.'/data/payload.json');
        $this->assertJson($content);

        $s = $this->createStub(StreamInterface::class);
        $s->method('getContents')->willReturn($content);

        $r = $this->createStub(RequestInterface::class);
        $r->method('getBody')->willReturn($s);
        $r->method('getHeader')
            ->willReturn(['application/json'], [self::SIGNATURE], ['application/json'], ['invalid']);

        // success
        $parser = new Parser(self::SECRET);
        $payload = $parser->extract($r);
        $this->assertEquals(Payload::class, $payload::class);
        $this->assertCount(2, $payload->dispatch);

        $this->expectException(InvalidSignatureException::class);
        $parser = new Parser(self::SECRET);
        $parser->extract($r);
    }
}
