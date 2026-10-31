<?php

namespace Uptimistic\CsCart\Tests;

use PHPUnit\Framework\TestCase;
use Tygh\Addons\Uptimistic\Signature;

class SignatureTest extends TestCase
{
    private const SECRET = 'a-report-secret-of-forty-characters-long';

    private const URI = '/api.php?_d=uptimistic/report';

    private const NOW = 1790000000;

    private function sign(string $uri, int $timestamp, string $secret = self::SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $uri, $secret);
    }

    public function test_a_signature_made_like_uptimistic_makes_it_is_valid(): void
    {
        $this->assertTrue(Signature::isValid(self::SECRET, (string) self::NOW, $this->sign(self::URI, self::NOW), self::URI, self::NOW));
    }

    public function test_the_query_string_is_part_of_the_signature(): void
    {
        $this->assertFalse(Signature::isValid(self::SECRET, (string) self::NOW, $this->sign('/api.php', self::NOW), self::URI, self::NOW));
    }

    public function test_a_wrong_secret_is_refused(): void
    {
        $this->assertFalse(Signature::isValid(self::SECRET, (string) self::NOW, $this->sign(self::URI, self::NOW, str_repeat('x', 40)), self::URI, self::NOW));
    }

    public function test_a_missing_signature_is_refused(): void
    {
        $this->assertFalse(Signature::isValid(self::SECRET, (string) self::NOW, '', self::URI, self::NOW));
        $this->assertFalse(Signature::isValid(self::SECRET, '', $this->sign(self::URI, self::NOW), self::URI, self::NOW));
    }

    public function test_requests_outside_the_tolerance_are_refused(): void
    {
        foreach ([self::NOW - 301, self::NOW + 301] as $timestamp) {
            $this->assertFalse(Signature::isValid(self::SECRET, (string) $timestamp, $this->sign(self::URI, $timestamp), self::URI, self::NOW));
        }

        $this->assertTrue(Signature::isValid(self::SECRET, (string) (self::NOW - 300), $this->sign(self::URI, self::NOW - 300), self::URI, self::NOW));
    }

    public function test_without_a_long_enough_secret_nothing_is_valid(): void
    {
        $this->assertFalse(Signature::isValid('short', (string) self::NOW, $this->sign(self::URI, self::NOW, 'short'), self::URI, self::NOW));
        $this->assertFalse(Signature::isValid('', (string) self::NOW, $this->sign(self::URI, self::NOW, ''), self::URI, self::NOW));
    }
}
