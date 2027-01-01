<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Json;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Exception\MalformedPayloadException;
use Waffle\Commons\Serializer\Exception\PayloadTooLargeException;

use function array_is_list;
use function is_array;
use function json_decode;
use function json_encode;
use function json_last_error;
use function json_last_error_msg;
use function json_validate;
use function sprintf;
use function strlen;

/**
 * Turns a request body into a decoded JSON object, within bounds, and a
 * normalized DTO back into JSON.
 *
 * Decoding is bounded before any parsing happens: a body longer than
 * `$maxBytes` is refused without being parsed (413), and nesting deeper than
 * `$maxDepth` is a parse error (400), like malformed JSON. A well-formed body that is not a JSON
 * object is a 422: a DTO is always an object.
 *
 * Encoding keeps a float's fraction (`2.0` stays `2.0`), and writes Unicode and
 * slashes unescaped: the output is UTF-8 JSON.
 */
final class JsonCodec
{
    public const int DEFAULT_MAX_BYTES = 1_048_576;
    public const int DEFAULT_MAX_DEPTH = 64;

    /** The deepest nesting json_decode() accepts. */
    public const int MAX_DEPTH = 2_147_483_647;

    /**
     * The limits are checked here, when the codec is built: a depth of 0 would make every decode throw an
     * untranslated ValueError, and a byte limit of 0 would refuse every body.
     *
     * @param int $maxBytes The longest body decoded, in bytes: at least 1.
     * @param int $maxDepth The deepest nesting decoded: from 1 to MAX_DEPTH.
     *
     * @throws InvalidArgumentException When a limit is out of range.
     */
    public function __construct(
        #[WorkerSafe(reason: 'a limit validated once, at construction; nothing reassigns it')]
        public private(set) int $maxBytes = self::DEFAULT_MAX_BYTES {
            set(int $value) {
                if ($value < 1) {
                    throw new InvalidArgumentException(sprintf(
                        "The JSON codec's maxBytes must be at least 1, %d given.",
                        $value,
                    ));
                }

                $this->maxBytes = $value;
            }
        },
        #[WorkerSafe(reason: 'a limit validated once, at construction; nothing reassigns it')]
        public private(set) int $maxDepth = self::DEFAULT_MAX_DEPTH {
            set(int $value) {
                if ($value < 1) {
                    throw new InvalidArgumentException(sprintf(
                        "The JSON codec's maxDepth must be at least 1, %d given.",
                        $value,
                    ));
                }

                if ($value > self::MAX_DEPTH) {
                    throw new InvalidArgumentException(sprintf(
                        "The JSON codec's maxDepth must be at most %d, %d given.",
                        self::MAX_DEPTH,
                        $value,
                    ));
                }

                $this->maxDepth = $value;
            }
        },
    ) {}

    /**
     * Decodes a JSON object into an associative array.
     *
     * @throws PayloadTooLargeException  When the body is longer than `$maxBytes`.
     * @throws MalformedPayloadException When it is not JSON, or nests deeper than `$maxDepth`.
     * @throws InvalidPayloadException   When it is JSON but not an object.
     */
    public function decodeObject(#[\SensitiveParameter] string $json): array
    {
        if (strlen($json) > $this->maxBytes) {
            throw new PayloadTooLargeException($this->maxBytes);
        }

        // Validated first: a JsonException thrown by json_decode() would keep the whole
        // body in its internal frame, past this parameter's #[\SensitiveParameter].
        // The exception built here starts in this frame, which is redacted.
        if (!json_validate($json, $this->maxDepth)) {
            throw new MalformedPayloadException(new JsonException(json_last_error_msg(), json_last_error()));
        }

        // Valid JSON within the depth, so it decodes. json_decode() returns its result
        // untyped: it is kept in a one-element list and narrowed in place.
        $decoded = [json_decode($json, true, $this->maxDepth)];

        // `{}` decodes to `[]`: an empty array is the empty object.
        if (!is_array($decoded[0]) || $decoded[0] !== [] && array_is_list($decoded[0])) {
            throw new InvalidPayloadException('The payload must be a JSON object.');
        }

        return $decoded[0];
    }

    /**
     * @param array|stdClass $value A normalized DTO.
     *
     * @throws JsonException When a value cannot be encoded (a string that is not UTF-8).
     */
    public function encode(#[\SensitiveParameter] array|stdClass $value): string
    {
        // No JSON_THROW_ON_ERROR: the exception json_encode() throws by itself would keep the whole value in its
        // internal frame, as in decodeObject(). The one built here starts in this frame, which is redacted.
        $json = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new JsonException(json_last_error_msg(), json_last_error());
        }

        return $json;
    }
}
