<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer;

use PHPUnit\Framework\Attributes\CoversNothing;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizerProvider;
use Waffle\Commons\Serializer\Serializer;
use WaffleTests\Commons\Serializer\Compiled\CompiledNormalizers;
use WaffleTests\Commons\Serializer\Fixture\Customer;

/**
 * A credential that comes in never goes out: the serializer writes every readable property, so a DTO keeps a
 * password, and any hash of it, out of its public properties, and a write-only field is never written.
 */
#[CoversNothing]
final class CredentialOutputTest extends AbstractTestCase
{
    public function testAPasswordThatComesInNeverGoesOutInAnyForm(): void
    {
        $needle = str_repeat('n33dle-', 4);
        $body = '{"id":"c-1","email":"ada@example.com","password":"' . $needle . '","alias":"Ada"}';

        foreach ([
            'compiled' => new CompiledNormalizers(),
            'interpreted' => new ShapeNormalizerProvider(),
        ] as $path => $normalizers) {
            $serializer = new Serializer($normalizers);
            $customer = $serializer->deserialize($body, Customer::class);
            static::assertTrue($customer->verifies($needle), $path . ': the credential is kept, inside.');
            $json = $serializer->serialize($customer);

            static::assertStringNotContainsString($needle, $json, $path);
            static::assertStringNotContainsString(hash('sha256', $needle), $json, $path);
            // Whatever the algorithm or the field name: no value written verifies against the password.
            foreach (self::strings(json_decode($json, true)) as $value) {
                static::assertFalse(password_verify($needle, $value), $path . ': a hash of the password went out.');
            }
            static::assertStringNotContainsStringIgnoringCase('password', $json, $path);
            static::assertStringNotContainsString('"alias"', $json, $path . ': a write-only field is never written.');
        }
    }

    /**
     * Every string in a decoded JSON value, at any depth.
     *
     * @return list<string>
     */
    private static function strings(string|int|float|bool|array|null $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if (!is_array($value)) {
            return [];
        }

        $strings = [];
        foreach (array_keys($value) as $key) {
            $item = [$value[$key] ?? null];
            if (is_string($item[0]) || is_array($item[0])) {
                $strings = [...$strings, ...self::strings($item[0])];
            }
        }

        return $strings;
    }
}
