<?php

namespace Mgknetcom\BgCouriers\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Records the answers of a courier's public demo into a fixture, or replays them.
 *
 *  - BG_COURIERS_RECORD=1: real requests go out, every answer is redacted and written to
 *    tests/Fixtures/<file>.json in the order it came.
 *  - otherwise: no network; the same answers are served back in the same order and every request must
 *    go to the same method and path as when it was recorded.
 *
 * Only the method, the URL and the answer are stored. Request bodies and headers (credentials) never
 * are. Personal data is replaced by key and by pattern, long lists are trimmed and PDF labels are
 * replaced by a stub.
 */
final class Recorder
{
    /** Keys whose values are personal data in any answer. */
    private const PERSONAL = [
        'phone', 'phones', 'phonenumber', 'email', 'emails', 'personalidnumber', 'iban', 'bic', 'molname',
        'contactname', 'ein', 'ddsein', 'ddseinprefix', 'cdpayiban', 'cdpaybic',
    ];

    /** Objects whose text values are all personal data (the parties of a shipment). */
    private const PARTIES = [
        'senderclient', 'receiverclient', 'senderagent', 'receiveragent', 'senderaddress', 'receiveraddress',
        'clientprofile', 'client', 'sender', 'receiver', 'recipient',
    ];

    /** Values that stay inside a party, so lookups still match on replay. */
    private const KEEP_IN_PARTY = ['id', 'code', 'countrycode', 'postcode', 'code2', 'code3', 'currency', 'type', 'officecode'];

    /** Lists longer than this are trimmed. */
    private const MAX_LIST = 30;

    /** At most this many matching items are kept from a long list. */
    private const MAX_KEPT = 100;

    private const PDF_STUB = "%PDF-1.4\n% Label recorded from a courier demo. The content was removed.\n%%EOF\n";

    /** @var list<array<string, mixed>> */
    private array $exchanges = [];

    /**
     * @param  list<string>  $keep  items of long lists that contain one of these texts are kept
     */
    private function __construct(private readonly string $file, private readonly array $keep) {}

    public static function recording(): bool
    {
        return in_array(getenv('BG_COURIERS_RECORD'), ['1', 'true'], true);
    }

    /**
     * @param  string  $name  path under tests/Fixtures without .json, e.g. "econt/live/catalogue"
     * @param  list<string>  $keep
     */
    public static function start(string $name, array $keep = []): self
    {
        $recorder = new self(dirname(__DIR__).'/Fixtures/'.$name.'.json', $keep);

        self::recording() ? $recorder->listen() : $recorder->replay();

        return $recorder;
    }

    /** Writes the fixture when recording, or checks that every recorded answer was used. */
    public function finish(): void
    {
        if (self::recording()) {
            if (! is_dir(dirname($this->file))) {
                mkdir(dirname($this->file), 0755, true);
            }

            file_put_contents($this->file, json_encode($this->exchanges, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

            return;
        }

        Assert::assertSame([], $this->exchanges, 'Not every recorded answer was used: re-record '.basename($this->file));
    }

    private function listen(): void
    {
        Http::allowStrayRequests();
        Http::globalMiddleware(fn (callable $handler): callable => function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $promise = $handler($request, $options);

            return $promise->then(function (ResponseInterface $response) use ($request): ResponseInterface {
                $this->exchanges[] = $this->capture($request, $response);
                $response->getBody()->rewind();

                return $response;
            });
        });
    }

    private function replay(): void
    {
        if (! is_file($this->file)) {
            throw new RuntimeException('Missing recording '.$this->file.'. Record it with BG_COURIERS_RECORD=1.');
        }

        $this->exchanges = json_decode((string) file_get_contents($this->file), true, flags: JSON_THROW_ON_ERROR);

        Http::fake(function (Request $request) {
            $next = array_shift($this->exchanges) ?? Assert::fail('No recorded answer left for '.$request->method().' '.$request->url());
            $path = fn (string $url): string => (string) parse_url($url, PHP_URL_PATH);

            Assert::assertSame($next['method'].' '.$path($next['url']), $request->method().' '.$path($request->url()), 'The requests changed: re-record '.basename($this->file));

            $body = match ($next['type']) {
                'json' => json_encode($next['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'pdf' => self::PDF_STUB,
                default => (string) $next['body'],
            };

            return Http::response($body, $next['status'], ['Content-Type' => $next['contentType']]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function capture(RequestInterface $request, ResponseInterface $response): array
    {
        $contentType = $response->getHeaderLine('Content-Type');
        $raw = (string) $response->getBody();
        $json = str_contains($contentType, 'json') ? json_decode($raw, true) : null;
        $type = match (true) {
            str_starts_with($raw, '%PDF') => 'pdf',
            is_array($json) => 'json',
            default => 'text',
        };

        return [
            'method' => $request->getMethod(),
            'url' => (string) $request->getUri()->withQuery('')->withUserInfo(''),
            'status' => $response->getStatusCode(),
            'contentType' => $contentType,
            'type' => $type,
            'body' => match ($type) {
                'pdf' => null,
                'json' => $this->redact($this->trim((array) $json)),
                default => self::scrub(mb_substr($raw, 0, 2000)),
            },
        ];
    }

    /**
     * Keeps whole-country lists small: items with one of the keep texts, else the first few.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function trim(array $data): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value) || ! array_is_list($value) || count($value) <= self::MAX_LIST) {
                continue;
            }

            $kept = array_values(array_filter($value, function (mixed $item): bool {
                $text = json_encode($item, JSON_UNESCAPED_UNICODE) ?: '';

                return array_filter($this->keep, fn (string $needle): bool => str_contains($text, $needle)) !== [];
            }));

            $data[$key] = $kept !== [] ? array_slice($kept, 0, self::MAX_KEPT) : array_slice($value, 0, 5);
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redact(array $data, bool $inParty = false): array
    {
        foreach ($data as $key => $value) {
            $lower = is_string($key) ? strtolower($key) : null;

            if ($value === null || is_bool($value)) {
                continue;
            }

            if ($lower !== null && in_array($lower, self::PERSONAL, true)) {
                $data[$key] = is_array($value) ? array_map(fn () => '[redacted]', $value) : '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value, $inParty || ($lower !== null && in_array($lower, self::PARTIES, true)));
            } elseif ($inParty && is_string($value) && $value !== '' && ! in_array($lower, self::KEEP_IN_PARTY, true) && ! is_numeric($value)) {
                $data[$key] = '[redacted]';
            } elseif (is_string($value)) {
                $data[$key] = self::scrub($value);
            }
        }

        return $data;
    }

    /** Bulgarian phone numbers and emails inside free text. */
    private static function scrub(string $text): string
    {
        $text = (string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[email]', $text);

        return (string) preg_replace('/(?<!\d)(?:\+?359|0)\s?8[7-9][\d\s]{7,9}(?<=\d)(?!\d)/', '[phone]', $text);
    }
}
