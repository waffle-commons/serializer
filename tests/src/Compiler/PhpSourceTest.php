<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Compiler;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Serializer\Compiler\PhpSource;
use WaffleTests\Commons\Serializer\AbstractTestCase;
use WaffleTests\Commons\Serializer\Fixture\Status;

#[CoversClass(PhpSource::class)]
final class PhpSourceTest extends AbstractTestCase
{
    public function testExportsEveryKindOfDefaultAsAPhpLiteral(): void
    {
        static::assertSame('null', PhpSource::export(null));
        static::assertSame('[]', PhpSource::export([]));
        static::assertSame('true', PhpSource::export(true));
        static::assertSame('false', PhpSource::export(false));
        static::assertSame('42', PhpSource::export(42));
        static::assertSame('1.5', PhpSource::export(1.5));
        static::assertSame("'it\\'s \\\\ here'", PhpSource::export('it\'s \\ here'));
        static::assertSame('\\' . Status::class . '::Paid', PhpSource::export(Status::Paid));
    }
}
