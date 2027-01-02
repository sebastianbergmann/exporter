<?php declare(strict_types=1);
/*
 * This file is part of sebastian/exporter.
 *
 * (c) Sebastian Bergmann <sebastian@phpunit.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace SebastianBergmann\Exporter;

use const COUNT_RECURSIVE;
use function assert;
use function bin2hex;
use function count;
use function get_resource_type;
use function gettype;
use function implode;
use function ini_get;
use function ini_set;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_nan;
use function is_object;
use function is_resource;
use function is_string;
use function mb_strlen;
use function mb_substr;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strlen;
use function strpbrk;
use function strtr;
use function var_export;
use BackedEnum;
use Google\Protobuf\Internal\Message;
use ReflectionClass;
use ReflectionObject;
use SebastianBergmann\RecursionContext\Context as RecursionContext;
use SplObjectStorage;
use stdClass;
use UnitEnum;

final readonly class Exporter
{
    /**
     * @var non-negative-int
     */
    private int $shortenArraysLongerThan;

    /**
     * @var positive-int
     */
    private int $maxLengthForStrings;
    private ?ObjectExporter $objectExporter;

    /**
     * @param non-negative-int $shortenArraysLongerThan
     * @param positive-int     $maxLengthForStrings
     */
    public function __construct(int $shortenArraysLongerThan = 0, int $maxLengthForStrings = 40, ?ObjectExporter $objectExporter = null)
    {
        $this->shortenArraysLongerThan = $shortenArraysLongerThan;
        $this->maxLengthForStrings     = $maxLengthForStrings;
        $this->objectExporter          = $objectExporter;
    }

    /**
     * Exports a value as a string.
     *
     * The output of this method is similar to the output of print_r(), but
     * improved in various aspects:
     *
     *  - NULL is rendered as "null" (instead of "")
     *  - TRUE is rendered as "true" (instead of "1")
     *  - FALSE is rendered as "false" (instead of "")
     *  - Strings are always quoted with single quotes
     *  - Carriage returns and newlines are normalized to \n
     *  - Recursion and repeated rendering is treated properly
     *
     * An implementation of ObjectExporter must pass the ExportContext it is
     * given to this method when it exports values that are nested in the
     * object it handles.
     *
     * @throws ObjectNotSupportedException
     */
    public function export(mixed $value, int $indentation = 0, ?ExportContext $context = null): string
    {
        return $this->recursiveExport($value, $indentation, $context);
    }

    /**
     * @param array<mixed> $data
     * @param positive-int $maxLengthForStrings
     *
     * @throws ObjectNotSupportedException
     */
    public function shortenedRecursiveExport(array &$data, int $maxLengthForStrings = 40, ?RecursionContext $processed = null): string
    {
        if ($maxLengthForStrings === 40) {
            $maxLengthForStrings = $this->maxLengthForStrings;
        }

        if ($processed === null) {
            $processed = new RecursionContext;
        }

        $overallCount = @count($data, COUNT_RECURSIVE);
        $counter      = 0;

        $export = $this->shortenedCountedRecursiveExport($data, $processed, $counter, $maxLengthForStrings);

        if ($this->shortenArraysLongerThan > 0 &&
            $overallCount > $this->shortenArraysLongerThan) {
            $export .= sprintf(', ...%d more elements', $overallCount - $this->shortenArraysLongerThan);
        }

        return $export;
    }

    /**
     * Exports a value into a single-line string.
     *
     * The output of this method is similar to the output of
     * SebastianBergmann\Exporter\Exporter::export().
     *
     * Newlines are replaced by the visible string '\n'.
     * Contents of arrays and objects (if any) are replaced by '...'.
     *
     * The representation a custom object exporter provides for an object is
     * used, but it is collapsed to a single line and shortened when it is
     * longer than $maxLengthForStrings.
     *
     * @param positive-int $maxLengthForStrings
     *
     * @throws ObjectNotSupportedException
     */
    public function shortenedExport(mixed $value, int $maxLengthForStrings = 40): string
    {
        if ($maxLengthForStrings === 40) {
            $maxLengthForStrings = $this->maxLengthForStrings;
        }

        if (is_string($value)) {
            return $this->shorten($this->exportString($value), $maxLengthForStrings);
        }

        if ($this->objectExporter !== null &&
            is_object($value) &&
            $this->objectExporter->handles($value)) {
            $context = new ExportContext;

            $context->beginExportByObjectExporter($value);

            return $this->shorten(
                $this->objectExporter->export($value, $this, 0, $context),
                $maxLengthForStrings,
            );
        }

        if ($value instanceof BackedEnum) {
            return sprintf(
                '%s Enum (%s, %s)',
                $value::class,
                $value->name,
                $this->export($value->value),
            );
        }

        if ($value instanceof UnitEnum) {
            return sprintf(
                '%s Enum (%s)',
                $value::class,
                $value->name,
            );
        }

        if (is_object($value)) {
            $properties = '';

            if ($this->countProperties($value) > 0) {
                $properties = '...';
            }

            return sprintf(
                '%s Object (%s)',
                $value::class,
                $properties,
            );
        }

        if (is_array($value)) {
            if (count($value) > 0) {
                return '[...]';
            }

            return '[]';
        }

        return $this->export($value);
    }

    /**
     * Returns whether a custom object exporter provides the representation
     * for an object.
     *
     * This is intended for code that renders objects itself and wants to use
     * the representation a custom object exporter provides when there is one.
     *
     * Bear in mind that an object that is (indirectly) nested in itself is
     * replaced with a reference to the object instead of being exported by a
     * custom object exporter again. A custom object exporter that implements
     * ObjectReferenceExporter may provide the representation of this
     * reference.
     */
    public function hasCustomRepresentationFor(object $object): bool
    {
        if ($this->objectExporter === null) {
            return false;
        }

        return $this->objectExporter->handles($object);
    }

    /**
     * Converts an object to an array containing all of its private, protected
     * and public properties.
     *
     * @return array<mixed>
     */
    public function toArray(mixed $value): array
    {
        if (!is_object($value)) {
            return (array) $value;
        }

        $properties = (array) $value;
        $shadowed   = $this->shadowedPropertyNames($properties);
        $array      = [];

        foreach ($properties as $key => $val) {
            $key = (string) $key;

            // Exception traces commonly reference hundreds to thousands of
            // objects currently loaded in memory. Including them in the result
            // has a severe negative performance impact.
            if ($key === "\0Error\0trace" || $key === "\0Exception\0trace") {
                continue;
            }

            // See https://github.com/php/php-src/commit/5721132
            if ($key === "\0gcdata") {
                continue;
            }

            // Properties are transformed to keys in the following way:
            // private   $propertyName => "\0DeclaringClassName\0propertyName"
            // protected $propertyName => "\0*\0propertyName"
            // public    $propertyName => "propertyName"
            //
            // A private property that is redeclared in a derived class and the
            // private property of the same name that it shadows both exist,
            // independently of each other. To keep one from overwriting the
            // other, the name of a shadowed private property is prefixed with
            // the name of the class that declares it.
            if (preg_match('/^\0([^\0]+)\0([^\0]+)$/', $key, $matches) === 1) {
                if ($matches[1] !== '*' && isset($shadowed[$matches[2]])) {
                    $key = $matches[1] . '::' . $matches[2];
                } else {
                    $key = $matches[2];
                }
            }

            $array[$key] = $val;
        }

        // Some internal classes like SplObjectStorage do not work with the
        // above (fast) mechanism nor with reflection in Zend.
        // Format the output similarly to print_r() in this case
        if ($value instanceof SplObjectStorage) {
            $key = null;

            if ($value->valid()) {
                $key = $value->key();
            }

            foreach ($value as $_value) {
                $array['Object #' . spl_object_id($_value)] = [
                    'obj' => $_value,
                    'inf' => $value->getInfo(),
                ];
            }

            if ($key !== null) {
                $value->seek($key);
            }
        }

        return $array;
    }

    public function countProperties(object $value): int
    {
        if (!$this->canBeReflected($value)) {
            // @codeCoverageIgnoreStart
            return count($this->toArray($value));
            // @codeCoverageIgnoreEnd
        }

        if (!$value instanceof stdClass) {
            // using ReflectionClass prevents initialization of potential lazy objects
            return count((new ReflectionClass($value))->getProperties());
        }

        return count((new ReflectionObject($value))->getProperties());
    }

    /**
     * Returns, as keys of the returned array, the names of properties that
     * are declared more than once in the inheritance chain of an object.
     *
     * This can only happen when a derived class redeclares a private property
     * that one of its parent classes also declares.
     *
     * @param array<array-key, mixed> $properties
     *
     * @return array<string, true>
     */
    private function shadowedPropertyNames(array $properties): array
    {
        $seen     = [];
        $shadowed = [];

        foreach ($properties as $key => $unused) {
            $key = (string) $key;

            if ($key === "\0Error\0trace" || $key === "\0Exception\0trace" || $key === "\0gcdata") {
                continue;
            }

            if (preg_match('/^\0[^\0]+\0([^\0]+)$/', $key, $matches) === 1) {
                $key = $matches[1];
            }

            if (isset($seen[$key])) {
                $shadowed[$key] = true;
            }

            $seen[$key] = true;
        }

        return $shadowed;
    }

    /**
     * @param array<mixed> $data
     * @param positive-int $maxLengthForStrings
     *
     * @throws ObjectNotSupportedException
     */
    private function shortenedCountedRecursiveExport(array &$data, RecursionContext $processed, int &$counter, int $maxLengthForStrings): string
    {
        $result = [];

        $array = $data;

        /* @noinspection UnusedFunctionResultInspection */
        $processed->add($data);

        foreach ($array as $key => $value) {
            if ($this->shortenArraysLongerThan > 0 &&
                $counter > $this->shortenArraysLongerThan) {
                break;
            }

            if (is_array($value)) {
                assert(isset($data[$key]) && (is_array($data[$key]) || is_object($data[$key])));

                if ($processed->contains($data[$key]) !== false) {
                    $result[] = '*RECURSION*';
                } else {
                    assert(is_array($data[$key]));

                    $result[] = '[' . $this->shortenedCountedRecursiveExport($data[$key], $processed, $counter, $maxLengthForStrings) . ']';
                }
            } else {
                $result[] = $this->shortenedExport($value, $maxLengthForStrings);
            }

            $counter++;
        }

        return implode(', ', $result);
    }

    /**
     * @throws ObjectNotSupportedException
     */
    private function recursiveExport(mixed &$value, int $indentation = 0, ?ExportContext $context = null): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            if ($value) {
                return 'true';
            }

            return 'false';
        }

        if (is_float($value)) {
            return $this->exportFloat($value);
        }

        if (gettype($value) === 'resource (closed)') {
            return 'resource (closed)';
        }

        if (is_resource($value)) {
            return sprintf(
                'resource(%d) of type (%s)',
                /** @phpstan-ignore cast.useless */
                (int) $value,
                get_resource_type($value),
            );
        }

        if (is_string($value)) {
            return $this->exportString($value);
        }

        if ($context === null) {
            $context = new ExportContext;
        }

        if (is_array($value)) {
            return $this->exportArray($value, $context, $indentation);
        }

        if (is_object($value)) {
            return $this->exportObject($value, $context, $indentation);
        }

        return var_export($value, true);
    }

    /**
     * Collapses a representation to a single line and shortens it when it is
     * longer than $maxLengthForStrings.
     *
     * @param positive-int $maxLengthForStrings
     */
    private function shorten(string $string, int $maxLengthForStrings): string
    {
        $string = str_replace(["\r", "\n"], '', $string);

        if (mb_strlen($string) > $maxLengthForStrings) {
            return mb_substr($string, 0, $maxLengthForStrings - 10) . '...' . mb_substr($string, -7);
        }

        return $string;
    }

    private function exportFloat(float $value): string
    {
        if (is_nan($value)) {
            return 'NAN';
        }

        if (is_infinite($value)) {
            if ($value > 0) {
                return 'INF';
            }

            return '-INF';
        }

        $precisionBackup = ini_get('precision');

        ini_set('precision', '-1');

        $valueAsString = (string) $value;

        ini_set('precision', $precisionBackup);

        // Add '.0' only if decimals and scientific notation are absent.
        if (strpbrk($valueAsString, '.E') === false) {
            return $valueAsString . '.0';
        }

        return $valueAsString;
    }

    private function exportString(string $value): string
    {
        // Match for most non-printable chars somewhat taking multibyte chars into account
        $unprintableCount = preg_match_all('/[^\x09-\x0d\x1b\x20-\xff]/', $value);

        if ($unprintableCount === false || $unprintableCount === 0) {
            return "'" .
                strtr(
                    $value,
                    [
                        "\r\n" => '\r\n' . "\n",
                        "\r"   => '\r' . "\n",
                        "\n"   => '\n' . "\n",
                    ],
                ) .
                "'";
        }

        // A NUL byte or a high ratio of unprintable bytes signals truly
        // binary data; keep the compact hex dump in those cases.
        if (str_contains($value, "\x00") || ($unprintableCount / strlen($value)) > 0.3) {
            return 'Binary String: 0x' . bin2hex($value);
        }

        // Mostly printable: keep printable bytes visible and escape only
        // the offending ones inline using PHP-style \xNN escapes.
        return 'Binary String: "' .
            preg_replace_callback(
                '/[\x00-\x1f\x7f"\\\\]/',
                static fn (array $m): string => match ($m[0]) {
                    "\t"    => '\t',
                    "\n"    => '\n',
                    "\r"    => '\r',
                    '"'     => '\"',
                    '\\'    => '\\\\',
                    default => sprintf('\x%02x', ord($m[0])),
                },
                $value,
            ) .
            '"';
    }

    /**
     * @param array<mixed> $value
     *
     * @throws ObjectNotSupportedException
     */
    private function exportArray(array &$value, ExportContext $context, int $indentation): string
    {
        if (($key = $context->contains($value)) !== false) {
            return 'Array &' . $key;
        }

        $array  = $value;
        $key    = $context->add($value);
        $values = '';

        if (count($array) > 0) {
            $whitespace = str_repeat(' ', 4 * $indentation);

            foreach ($array as $k => $v) {
                $values .=
                    $whitespace
                    . '    ' .
                    $this->recursiveExport($k, $indentation)
                    . ' => ' .
                    /** @phpstan-ignore offsetAccess.invalidOffset */
                    $this->recursiveExport($value[$k], $indentation + 1, $context)
                    . ",\n";
            }

            $values = "\n" . $values . $whitespace;
        }

        return 'Array &' . (string) $key . ' [' . $values . ']';
    }

    /**
     * @throws ObjectNotSupportedException
     */
    private function exportObject(object $value, ExportContext $context, int $indentation): string
    {
        $class = $value::class;

        if ($this->objectExporter !== null) {
            // An object that is (indirectly) nested in itself cannot be
            // exported by a custom object exporter without recursing
            // infinitely and is therefore replaced with a reference to the
            // object. A custom object exporter may provide the representation
            // of this reference, but it is not given the opportunity to
            // export the object again.
            if ($context->isBeingExportedByObjectExporter($value)) {
                if ($this->objectExporter instanceof ObjectReferenceExporter) {
                    $reference = $this->objectExporter->exportReference($value);

                    if ($reference !== null) {
                        return $reference;
                    }
                }

                return $class . ' Object #' . spl_object_id($value);
            }

            // A custom object exporter is responsible for the entire
            // representation of the object it handles. Therefore, it is asked
            // for that representation before the recursion context is
            // consulted: every occurrence of such an object is exported the
            // same way instead of repeated occurrences being replaced with a
            // reference to the object.
            if ($this->objectExporter->handles($value)) {
                $context->beginExportByObjectExporter($value);

                try {
                    return $this->objectExporter->export($value, $this, $indentation, $context);
                } finally {
                    $context->endExportByObjectExporter($value);
                }
            }
        }

        // Enums are handled after a custom object exporter has been consulted
        // so that the representation of an enum can be customized, but before
        // the recursion context is consulted because an enum case is a
        // singleton for which a reference to a previous occurrence would be
        // less informative than the representation itself.
        if ($value instanceof BackedEnum) {
            return sprintf(
                '%s Enum #%d (%s, %s)',
                $class,
                spl_object_id($value),
                $value->name,
                $this->export($value->value),
            );
        }

        if ($value instanceof UnitEnum) {
            return sprintf(
                '%s Enum #%d (%s)',
                $class,
                spl_object_id($value),
                $value->name,
            );
        }

        if ($context->contains($value) !== false) {
            return $class . ' Object #' . spl_object_id($value);
        }

        $context->add($value);

        $array  = $this->toArray($value);
        $buffer = '';

        if (count($array) > 0) {
            $whitespace = str_repeat(' ', 4 * $indentation);

            foreach ($array as $k => $v) {
                $buffer .=
                    $whitespace
                    . '    ' .
                    $this->recursiveExport($k, $indentation)
                    . ' => ' .
                    $this->recursiveExport($v, $indentation + 1, $context)
                    . ",\n";
            }

            $buffer = "\n" . $buffer . $whitespace;
        }

        return $class . ' Object #' . spl_object_id($value) . ' (' . $buffer . ')';
    }

    private function canBeReflected(object $object): bool
    {
        /** @phpstan-ignore class.notFound */
        if ($object instanceof Message) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return true;
    }
}
