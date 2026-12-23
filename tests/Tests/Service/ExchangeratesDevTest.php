<?php

declare(strict_types=1);

/*
 * This file is part of Exchanger.
 *
 * (c) Florian Voutzinos <florian@voutzinos.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Exchanger\Tests\Service;

use Exchanger\Contract\ExchangeRateQuery as ExchangeRateQueryContract;
use Exchanger\Contract\ExchangeRateService;
use Exchanger\CurrencyPair;
use Exchanger\Exception\Exception;
use Exchanger\Exception\UnsupportedCurrencyPairException;
use Exchanger\Exception\UnsupportedDateException;
use Exchanger\ExchangeRateQuery;
use Exchanger\HistoricalExchangeRateQuery;
use Exchanger\Service\ExchangeratesDev;
use Exchanger\Tests\FileContents;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

final class ExchangeratesDevTest extends HttpServiceContractTestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/Service/ExchangeratesDev/';

    #[Test]
    public function it_throws_an_exception_when_api_key_option_missing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('api_key');

        new ExchangeratesDev($this->createStub(ClientInterface::class));
    }

    #[Test]
    public function it_supports_latest_queries_and_historical_queries_from_1980(): void
    {
        $service = $this->service($this->createStub(ClientInterface::class));
        $pair = CurrencyPair::createFromString('EUR/USD');

        $this->assertTrue($service->supportQuery(new ExchangeRateQuery($pair)));
        $this->assertTrue($service->supportQuery(new HistoricalExchangeRateQuery($pair, new \DateTime('2024-01-15'))));
        $this->assertTrue($service->supportQuery(new HistoricalExchangeRateQuery($pair, new \DateTime('1980-01-02'))));
        $this->assertFalse($service->supportQuery(new HistoricalExchangeRateQuery($pair, new \DateTime('1980-01-01'))));
        $this->assertFalse($service->supportQuery(new HistoricalExchangeRateQuery($pair, new \DateTime('1979-12-31'))));
    }

    #[Test]
    public function it_fetches_a_latest_rate_and_sends_the_key_in_a_header(): void
    {
        $pair = CurrencyPair::createFromString('USD/EUR');
        $url = 'https://api.exchangerates.dev/v1/rates/USD/EUR?decimal_places=18';
        $headerCheck = fn(RequestInterface $request): bool => 'secret' === $request->getHeaderLine('X-API-Key')
            && !str_contains((string) $request->getUri(), 'secret');
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('latest-usd-eur.json'), 200, $headerCheck));

        $rate = $service->getExchangeRate(new ExchangeRateQuery($pair));

        $this->assertSame(0.9355, $rate->getValue());
        $this->assertSame('2026-12-22', $rate->getDate()->format('Y-m-d'));
        $this->assertSame('exchangerates_dev', $rate->getProviderName());
        $this->assertSame($pair, $rate->getCurrencyPair());
    }

    #[Test]
    public function it_keeps_the_digits_of_a_small_rate(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/JPY/USD?decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('latest-jpy-usd.json')));

        $rate = $service->getExchangeRate(new ExchangeRateQuery(CurrencyPair::createFromString('JPY/USD')));

        $this->assertSame(0.006184911537210283, $rate->getValue());
    }

    #[Test]
    public function it_fetches_a_historical_rate(): void
    {
        $pair = CurrencyPair::createFromString('USD/EUR');
        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2024-01-15?symbols=EUR&decimal_places=18';
        $headerCheck = fn(RequestInterface $request): bool => 'secret' === $request->getHeaderLine('X-API-Key');
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('historical-usd-eur.json'), 200, $headerCheck));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery($pair, new \DateTime('2024-01-15')));

        $this->assertSame(0.9137, $rate->getValue());
        $this->assertSame('2024-01-15', $rate->getDate()->format('Y-m-d'));
        $this->assertSame('exchangerates_dev', $rate->getProviderName());
        $this->assertSame($pair, $rate->getCurrencyPair());
    }

    #[Test]
    public function it_dates_a_weekend_rate_with_the_day_it_comes_from(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2026-12-19?symbols=EUR&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('historical-weekend-usd-eur.json')));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'), new \DateTime('2026-12-19')));

        $this->assertSame(0.9342, $rate->getValue());
        // 19 December 2026 is a Saturday: the API answers with Friday's rate and says so.
        $this->assertSame('2026-12-18', $rate->getDate()->format('Y-m-d'));
    }

    #[Test]
    public function it_dates_a_weekend_rate_when_the_base_is_not_usd(): void
    {
        // The API lists the base (not the quote) in fallback_dates when the base is not USD.
        $url = 'https://api.exchangerates.dev/v1/rates/historical/EUR/2026-12-19?symbols=USD&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('historical-weekend-eur-usd.json')));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('EUR/USD'), new \DateTime('2026-12-19')));

        $this->assertSame(1.0704345964461572, $rate->getValue());
        $this->assertSame('2026-12-18', $rate->getDate()->format('Y-m-d'));
    }

    #[Test]
    public function it_dates_a_cross_pair_rate_with_the_older_of_its_two_currencies(): void
    {
        $body = '{"success":true,"data":{"requested_date":"2026-12-19","base":"GBP","as_of":"2026-12-19T00:00:00Z","rates":{"JPY":206.655912},"fallback_dates":{"GBP":"2026-12-17","JPY":"2026-12-18"}}}';
        $url = 'https://api.exchangerates.dev/v1/rates/historical/GBP/2026-12-19?symbols=JPY&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $body));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('GBP/JPY'), new \DateTime('2026-12-19')));

        $this->assertSame('2026-12-17', $rate->getDate()->format('Y-m-d'));
    }

    #[Test]
    public function it_reads_the_fallback_dates_of_the_real_cross_pair_reply(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/historical/GBP/2026-12-19?symbols=JPY&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('historical-weekend-gbp-jpy.json')));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('GBP/JPY'), new \DateTime('2026-12-19')));

        $this->assertSame(206.65591184, $rate->getValue());
        $this->assertSame('2026-12-18', $rate->getDate()->format('Y-m-d'));
    }

    #[Test]
    public function it_dates_a_latest_rate_with_the_older_currency_when_the_reply_lists_one(): void
    {
        // The docs say as_of is the newer of the two dates and fallback_dates names the currency with the older rate.
        $body = '{"success":true,"data":{"base":"USD","quote":"EUR","rate":0.9355,"as_of":"2026-12-22T00:00:00Z","fallback_dates":{"EUR":"2026-12-19"}}}';
        $url = 'https://api.exchangerates.dev/v1/rates/USD/EUR?decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $body));

        $rate = $service->getExchangeRate(new ExchangeRateQuery(CurrencyPair::createFromString('USD/EUR')));

        $this->assertSame('2026-12-19', $rate->getDate()->format('Y-m-d'));
    }

    #[Test]
    public function it_accepts_lowercase_currency_codes_on_both_queries(): void
    {
        $pair = new CurrencyPair('usd', 'eur');

        $latest = $this->service($this->getHttpAdapterMock('https://api.exchangerates.dev/v1/rates/USD/EUR?decimal_places=18', $this->fixture('latest-usd-eur.json')))
            ->getExchangeRate(new ExchangeRateQuery($pair));
        $this->assertSame(0.9355, $latest->getValue());

        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2024-01-15?symbols=EUR&decimal_places=18';
        $historical = $this->service($this->getHttpAdapterMock($url, $this->fixture('historical-usd-eur.json')))
            ->getExchangeRate(new HistoricalExchangeRateQuery($pair, new \DateTimeImmutable('2024-01-15')));
        $this->assertSame(0.9137, $historical->getValue());
        $this->assertSame($pair, $historical->getCurrencyPair());
    }

    #[Test]
    public function it_reports_an_unsupported_currency_code_as_an_unsupported_pair(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/USD/ZZZ?decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('error-invalid-asset.json'), 400));

        $this->expectException(UnsupportedCurrencyPairException::class);

        $service->getExchangeRate(new ExchangeRateQuery(CurrencyPair::createFromString('USD/ZZZ')));
    }

    #[Test]
    public function it_reports_a_retired_currency_as_unsupported_for_the_latest_rate(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/USD/DEM?decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('error-rate-unavailable.json'), 404));

        $this->expectException(UnsupportedCurrencyPairException::class);

        $service->getExchangeRate(new ExchangeRateQuery(CurrencyPair::createFromString('USD/DEM')));
    }

    #[Test]
    public function it_reports_a_date_without_history_as_an_unsupported_date(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2026-12-01?symbols=DEM&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('error-historical-unavailable.json'), 404));

        $this->expectException(UnsupportedDateException::class);

        $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/DEM'), new \DateTime('2026-12-01')));
    }

    #[Test]
    public function it_rejects_a_date_before_the_history_starts_without_a_request(): void
    {
        $this->expectException(UnsupportedDateException::class);

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $service = $this->service($client);
        $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'), new \DateTime('1979-12-31')));
    }

    #[Test]
    public function it_reports_a_future_date_as_a_service_error(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2027-06-01?symbols=EUR&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('error-future-date.json'), 400));

        try {
            $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'), new \DateTime('2027-06-01')));
            $this->fail('Expected an exception.');
        } catch (Exception $exception) {
            $this->assertNotInstanceOf(UnsupportedDateException::class, $exception);
            $this->assertStringContainsString('Date must not be in the future.', $exception->getMessage());
            $this->assertStringContainsString('400', $exception->getMessage());
            $this->assertStringContainsString('invalid_date', $exception->getMessage());
        }
    }

    #[Test]
    public function it_reports_a_rejected_key_without_showing_it(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/USD/EUR?decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('error-invalid-key.json'), 401));

        try {
            $service->getExchangeRate(new ExchangeRateQuery(CurrencyPair::createFromString('USD/EUR')));
            $this->fail('Expected an exception.');
        } catch (Exception $exception) {
            $this->assertNotInstanceOf(UnsupportedCurrencyPairException::class, $exception);
            $this->assertStringContainsString('401', $exception->getMessage());
            $this->assertStringContainsString('invalid_api_key', $exception->getMessage());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    #[Test]
    public function it_reports_a_success_reply_without_a_usable_rate_as_a_service_error(): void
    {
        $latest = ['{"success":true,"data":{}}', '{"success":true,"data":{"rate":0}}', '{"success":true,"data":{"rate":"abc"}}', '{"success":true}', '{"success":false,"data":{"rate":0.9}}'];
        foreach ($latest as $body) {
            $url = 'https://api.exchangerates.dev/v1/rates/USD/EUR?decimal_places=18';
            $service = $this->service($this->getHttpAdapterMock($url, $body));

            try {
                $service->getExchangeRate(new ExchangeRateQuery(CurrencyPair::createFromString('USD/EUR')));
                $this->fail('Expected an exception for ' . $body);
            } catch (Exception $exception) {
                $this->assertNotInstanceOf(UnsupportedCurrencyPairException::class, $exception);
            }
        }

        $historical = ['{"success":true,"data":{"rates":{}}}', '{"success":true,"data":{"rates":{"EUR":0}}}', '{"success":true,"data":{"rates":{"EUR":"abc"}}}', '{"success":true,"data":{"rates":{"GBP":0.8}}}', '{"success":true,"data":{}}'];
        foreach ($historical as $body) {
            $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2024-01-15?symbols=EUR&decimal_places=18';
            $service = $this->service($this->getHttpAdapterMock($url, $body));

            try {
                $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'), new \DateTime('2024-01-15')));
                $this->fail('Expected an exception for ' . $body);
            } catch (Exception $exception) {
                $this->assertNotInstanceOf(UnsupportedCurrencyPairException::class, $exception);
                $this->assertNotInstanceOf(UnsupportedDateException::class, $exception);
            }
        }
    }

    #[Test]
    public function it_falls_back_to_the_query_date_when_the_reply_has_no_usable_date(): void
    {
        $body = '{"success":true,"data":{"requested_date":"2024-01-15","base":"USD","as_of":"soon","rates":{"EUR":0.9137}}}';
        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2024-01-15?symbols=EUR&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $body));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'), new \DateTime('2024-01-15')));

        $this->assertSame('2024-01-15', $rate->getDate()->format('Y-m-d'));
    }

    #[Test]
    public function it_sends_the_calendar_day_of_the_query_whatever_its_time_zone(): void
    {
        $url = 'https://api.exchangerates.dev/v1/rates/historical/USD/2024-01-15?symbols=EUR&decimal_places=18';
        $service = $this->service($this->getHttpAdapterMock($url, $this->fixture('historical-usd-eur.json')));

        $rate = $service->getExchangeRate(new HistoricalExchangeRateQuery(
            CurrencyPair::createFromString('USD/EUR'),
            new \DateTimeImmutable('2024-01-15 03:00:00', new \DateTimeZone('Australia/Melbourne')),
        ));

        $this->assertSame(0.9137, $rate->getValue());
    }

    #[Test]
    public function it_has_a_name(): void
    {
        $this->assertSame('exchangerates_dev', $this->service($this->createStub(ClientInterface::class))->getName());
    }

    #[\Override]
    protected function createService(ClientInterface $httpClient, array $options): ExchangeRateService
    {
        return new ExchangeratesDev($httpClient, null, $options);
    }

    #[\Override]
    protected function validOptions(): array
    {
        return ['api_key' => self::SECRET];
    }

    #[\Override]
    protected function requiredOptions(): array
    {
        return ['api_key'];
    }

    #[\Override]
    protected function supportedQuery(): ExchangeRateQueryContract
    {
        return new ExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'));
    }

    #[\Override]
    protected function unsupportedHistoricalQuery(): ?ExchangeRateQueryContract
    {
        return new HistoricalExchangeRateQuery(CurrencyPair::createFromString('USD/EUR'), new \DateTimeImmutable('1979-12-31'));
    }

    #[\Override]
    protected function successfulResponseBody(): string
    {
        return $this->fixture('latest-usd-eur.json');
    }

    private function service(ClientInterface $httpClient): ExchangeratesDev
    {
        return new ExchangeratesDev($httpClient, null, ['api_key' => 'secret']);
    }

    private function fixture(string $name): string
    {
        return FileContents::read(self::FIXTURES . $name);
    }
}
