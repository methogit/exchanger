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

namespace Exchanger\Service;

use Exchanger\Contract\CurrencyPair;
use Exchanger\Contract\ExchangeRate as ExchangeRateContract;
use Exchanger\Contract\ExchangeRateQuery;
use Exchanger\Contract\HistoricalExchangeRateQuery;
use Exchanger\Exception\Exception;
use Exchanger\Exception\UnsupportedCurrencyPairException;
use Exchanger\Exception\UnsupportedDateException;
use Exchanger\StringUtil;

/**
 * exchangerates.dev Service.
 *
 * Daily fiat reference rates. The key is sent in the X-API-Key header, not in the URL.
 *
 * @see https://exchangerates.dev/docs/
 */
final class ExchangeratesDev extends HttpService
{
    use SupportsHistoricalQueries;

    public const API_KEY_OPTION = 'api_key';

    public const API_KEY_HEADER = 'X-API-Key';

    public const LATEST_URL = 'https://api.exchangerates.dev/v1/rates/%s/%s?decimal_places=18';

    public const HISTORICAL_URL = 'https://api.exchangerates.dev/v1/rates/historical/%s/%s?symbols=%s&decimal_places=18';

    /** The first day with history. */
    private const FIRST_HISTORICAL_DATE = '1980-01-02';

    /** {@inheritdoc} */
    #[\Override]
    public function processOptions(array &$options): void
    {
        if (!isset($options[self::API_KEY_OPTION])) {
            throw new \InvalidArgumentException('The "api_key" option must be provided.');
        }
    }

    /** {@inheritdoc} */
    #[\Override]
    public function supportQuery(ExchangeRateQuery $exchangeQuery): bool
    {
        if ($exchangeQuery instanceof HistoricalExchangeRateQuery) {
            return $exchangeQuery->getDate()->format('Y-m-d') >= self::FIRST_HISTORICAL_DATE;
        }

        return true;
    }

    /** {@inheritdoc} */
    #[\Override]
    protected function getLatestExchangeRate(ExchangeRateQuery $exchangeQuery): ExchangeRateContract
    {
        $currencyPair = $exchangeQuery->getCurrencyPair();
        $base = strtoupper($currencyPair->getBaseCurrency());
        $quote = strtoupper($currencyPair->getQuoteCurrency());
        $url = sprintf(self::LATEST_URL, rawurlencode($base), rawurlencode($quote));

        $data = $this->fetch($url, $currencyPair, null);

        if (!isset($data['rate']) || !is_numeric($data['rate']) || (float) $data['rate'] <= 0) {
            throw new Exception('The response has no rate.');
        }

        return $this->createRate($currencyPair, (float) $data['rate'], $this->rateDate($data, $base, $quote, null));
    }

    /** {@inheritdoc} */
    #[\Override]
    protected function getHistoricalExchangeRate(HistoricalExchangeRateQuery $exchangeQuery): ExchangeRateContract
    {
        if (!$this->supportQuery($exchangeQuery)) {
            throw new UnsupportedDateException($exchangeQuery->getDate(), $this);
        }

        $currencyPair = $exchangeQuery->getCurrencyPair();
        $base = strtoupper($currencyPair->getBaseCurrency());
        $quote = strtoupper($currencyPair->getQuoteCurrency());
        $url = sprintf(
            self::HISTORICAL_URL,
            rawurlencode($base),
            $exchangeQuery->getDate()->format('Y-m-d'),
            rawurlencode($quote),
        );

        $data = $this->fetch($url, $currencyPair, $exchangeQuery->getDate());

        if (!isset($data['rates'][$quote]) || !is_numeric($data['rates'][$quote]) || (float) $data['rates'][$quote] <= 0) {
            throw new Exception('The response has no rate.');
        }

        return $this->createRate($currencyPair, (float) $data['rates'][$quote], $this->rateDate($data, $base, $quote, $exchangeQuery->getDate()));
    }

    /** {@inheritdoc} */
    #[\Override]
    public function getName(): string
    {
        return 'exchangerates_dev';
    }

    /**
     * Calls the API and returns the "data" object of a successful reply.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function fetch(string $url, CurrencyPair $currencyPair, ?\DateTimeInterface $date): array
    {
        $response = $this->getResponse($url, [
            'Accept' => 'application/json',
            self::API_KEY_HEADER => (string) $this->options[self::API_KEY_OPTION],
        ]);
        $status = $response->getStatusCode();

        try {
            $body = StringUtil::jsonToArray($response->getBody()->__toString());
        } catch (\Throwable $thrown) {
            throw new Exception(sprintf('Failed to parse the response (HTTP response code %d)', $status), 0, $thrown);
        }

        if (200 !== $status || true !== ($body['success'] ?? null)) {
            $code = $this->errorField($body, 'code');
            $message = $this->errorField($body, 'message');

            // Answers about the query itself are permanent. Everything else is a service error.
            if ('invalid_asset' === $code || 'rate_unavailable' === $code) {
                throw new UnsupportedCurrencyPairException($currencyPair, $this);
            }
            if ('historical_data_unavailable' === $code && null !== $date) {
                throw new UnsupportedDateException($date, $this);
            }

            throw new Exception(sprintf('%s (HTTP response code %d%s)', '' !== $message ? $message : 'Failed', $status, '' !== $code ? ', ' . $code : ''));
        }

        if (!is_array($body['data'] ?? null)) {
            throw new Exception(sprintf('The response has no data (HTTP response code %d)', $status));
        }

        return $body['data'];
    }

    /**
     * A text field of the reply's "error" object, or '' when it is missing.
     *
     * @param array<array-key, mixed> $body
     */
    private function errorField(array $body, string $field): string
    {
        $error = $body['error'] ?? null;
        $value = is_array($error) ? ($error[$field] ?? null) : null;

        return is_string($value) ? $value : '';
    }

    /**
     * The day a rate is from. A day without a rate (a weekend, for example) gets the most recent earlier rate, and
     * the API names those currencies in "fallback_dates", the base too when it is not USD. A pair is only as recent as
     * its older currency, so the oldest of those days and "as_of" is the date of the rate.
     *
     * @param array<array-key, mixed> $data
     */
    private function rateDate(array $data, string $base, string $quote, ?\DateTimeInterface $default): \DateTimeInterface
    {
        $fallbackDates = is_array($data['fallback_dates'] ?? null) ? $data['fallback_dates'] : [];
        $days = [];

        foreach ([$data['as_of'] ?? null, $fallbackDates[$base] ?? null, $fallbackDates[$quote] ?? null] as $value) {
            if (is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
                $days[] = substr($value, 0, 10);
            }
        }

        if ([] !== $days) {
            try {
                return new \DateTime(min($days), new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                // Fall through to the default.
            }
        }

        return $default ?? new \DateTime();
    }
}
