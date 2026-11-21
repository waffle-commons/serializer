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
            $json = $serializer->serialize($serializer->deserialize($body, Customer::class));

            static::assertStringNotContainsString($needle, $json, $path);
            static::assertStringNotContainsString(hash('sha256', $needle), $json, $path);
            static::assertStringNotContainsString('$2y$', $json, $path . ': no password_hash() output either.');
            static::assertStringNotContainsStringIgnoringCase('password', $json, $path);
            static::assertStringNotContainsString('"alias"', $json, $path . ': a write-only field is never written.');
        }
    }
}
