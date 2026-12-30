<?php

namespace Native\Mobile\Support\Ios;

use InvalidArgumentException;

/**
 * Reads the targets in a `project.pbxproj` and sets per-target signing.
 *
 * The file is an old-style (OpenStep) property list. It is parsed to find
 * targets and their build settings, but edits are made to the text in place so
 * that everything else in the file, comments included, stays byte for byte.
 */
class XcodeProject
{
    /** @var array<string, mixed> */
    protected array $project;

    protected int $position = 0;

    public function __construct(protected string $contents)
    {
        $this->project = $this->parse($contents);
    }

    public static function fromFile(string $path): static
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Xcode project not found: {$path}");
        }

        return new static((string) file_get_contents($path));
    }

    public function contents(): string
    {
        return $this->contents;
    }

    public function save(string $path): void
    {
        file_put_contents($path, $this->contents);
    }

    /**
     * The targets a scheme builds when it builds the named target: that target
     * and everything it depends on, keyed by target ID.
     *
     * @return array<string, array{name: string, product_type: string, configurations: array<string, array{id: string, settings: array<string, mixed>}>}>
     */
    public function targetsBuiltBy(string $targetName): array
    {
        $objects = $this->objects();

        $rootId = null;
        foreach ($objects as $id => $object) {
            if (($object['isa'] ?? null) === 'PBXNativeTarget' && ($object['name'] ?? null) === $targetName) {
                $rootId = $id;
                break;
            }
        }

        if ($rootId === null) {
            return [];
        }

        $targets = [];
        $pending = [$rootId];

        while ($pending !== []) {
            $id = array_shift($pending);

            if (isset($targets[$id]) || ($objects[$id]['isa'] ?? null) !== 'PBXNativeTarget') {
                continue;
            }

            $target = $objects[$id];
            $targets[$id] = [
                'name' => (string) ($target['name'] ?? $id),
                'product_type' => (string) ($target['productType'] ?? ''),
                'configurations' => $this->configurationsFor($target),
            ];

            foreach ($target['dependencies'] ?? [] as $dependencyId) {
                $dependency = $objects[$dependencyId] ?? [];

                if (isset($dependency['target'])) {
                    $pending[] = $dependency['target'];
                }
            }
        }

        return $targets;
    }

    /**
     * Set PROVISIONING_PROFILE_SPECIFIER on every build configuration whose
     * PRODUCT_BUNDLE_IDENTIFIER is the given bundle ID.
     *
     * @return list<string> Names of the targets that were changed.
     */
    public function assignProvisioningProfile(string $bundleId, string $profile): array
    {
        $changed = [];

        foreach ($this->objects() as $target) {
            if (($target['isa'] ?? null) !== 'PBXNativeTarget') {
                continue;
            }

            foreach ($this->configurationsFor($target) as $configuration) {
                if (($configuration['settings']['PRODUCT_BUNDLE_IDENTIFIER'] ?? null) !== $bundleId) {
                    continue;
                }

                $this->setBuildSetting($configuration['id'], 'PROVISIONING_PROFILE_SPECIFIER', $profile);
                $changed[(string) ($target['name'] ?? '')] = true;
            }
        }

        $this->project = $this->parse($this->contents);

        return array_keys($changed);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function objects(): array
    {
        return $this->project['objects'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, array{id: string, settings: array<string, mixed>}>
     */
    protected function configurationsFor(array $target): array
    {
        $objects = $this->objects();
        $list = $objects[$target['buildConfigurationList'] ?? ''] ?? [];
        $configurations = [];

        foreach ($list['buildConfigurations'] ?? [] as $configurationId) {
            $configuration = $objects[$configurationId] ?? null;

            if ($configuration === null) {
                continue;
            }

            $configurations[(string) ($configuration['name'] ?? $configurationId)] = [
                'id' => $configurationId,
                'settings' => $configuration['buildSettings'] ?? [],
            ];
        }

        return $configurations;
    }

    protected function setBuildSetting(string $configurationId, string $key, string $value): void
    {
        $header = '/^([ \t]*)'.preg_quote($configurationId, '/').'(?: \/\*.*?\*\/)? = \{/m';

        if (! preg_match($header, $this->contents, $match, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $start = $match[0][1];
        $indent = $match[1][0];
        $end = strpos($this->contents, "\n".$indent.'};', $start);
        $end = $end === false ? strlen($this->contents) : $end;
        $object = substr($this->contents, $start, $end - $start);
        $line = $key.' = '.$this->quote($value).';';

        $existing = '/^([ \t]*)'.preg_quote($key, '/').' = [^;\n]*;/m';

        if (preg_match($existing, $object)) {
            $object = preg_replace($existing, '${1}'.str_replace(['\\', '$'], ['\\\\', '\$'], $line), $object, 1);
        } elseif (preg_match('/^([ \t]*)buildSettings = \{[ \t]*$/m', $object, $settings, PREG_OFFSET_CAPTURE)) {
            $at = $settings[0][1] + strlen($settings[0][0]);
            $object = substr($object, 0, $at)."\n".$settings[1][0]."\t".$line.substr($object, $at);
        } else {
            return;
        }

        $this->contents = substr($this->contents, 0, $start).$object.substr($this->contents, $end);
    }

    protected function quote(string $value): string
    {
        return '"'.addcslashes($value, '"\\').'"';
    }

    /**
     * @return array<string, mixed>
     */
    protected function parse(string $contents): array
    {
        $this->position = 0;
        $this->contents = $contents;

        $this->skipWhitespaceAndComments();
        $value = $this->parseValue();

        if (! is_array($value)) {
            throw new InvalidArgumentException('Xcode project is not a property list dictionary');
        }

        return $value;
    }

    protected function parseValue(): mixed
    {
        $this->skipWhitespaceAndComments();
        $char = $this->contents[$this->position] ?? '';

        return match ($char) {
            '{' => $this->parseDictionary(),
            '(' => $this->parseArray(),
            '"' => $this->parseQuotedString(),
            default => $this->parseUnquotedString(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseDictionary(): array
    {
        $this->position++;
        $dictionary = [];

        while (true) {
            $this->skipWhitespaceAndComments();

            if (($this->contents[$this->position] ?? '}') === '}') {
                $this->position++;

                return $dictionary;
            }

            $key = (string) $this->parseValue();
            $this->expect('=');
            $dictionary[$key] = $this->parseValue();
            $this->expect(';');
        }
    }

    /**
     * @return list<mixed>
     */
    protected function parseArray(): array
    {
        $this->position++;
        $array = [];

        while (true) {
            $this->skipWhitespaceAndComments();

            if (($this->contents[$this->position] ?? ')') === ')') {
                $this->position++;

                return $array;
            }

            $array[] = $this->parseValue();
            $this->skipWhitespaceAndComments();

            if (($this->contents[$this->position] ?? '') === ',') {
                $this->position++;
            }
        }
    }

    protected function parseQuotedString(): string
    {
        $this->position++;
        $value = '';
        $length = strlen($this->contents);

        while ($this->position < $length) {
            $char = $this->contents[$this->position++];

            if ($char === '"') {
                return $value;
            }

            if ($char === '\\' && $this->position < $length) {
                $next = $this->contents[$this->position++];
                $value .= match ($next) {
                    'n' => "\n",
                    't' => "\t",
                    'r' => "\r",
                    default => $next,
                };

                continue;
            }

            $value .= $char;
        }

        throw new InvalidArgumentException('Unterminated string in Xcode project');
    }

    protected function parseUnquotedString(): string
    {
        if (! preg_match('/(?:[^\s;,=(){}"\/]|\/(?![*\/]))+/A', $this->contents, $match, 0, $this->position)) {
            throw new InvalidArgumentException("Unexpected character in Xcode project at offset {$this->position}");
        }

        $this->position += strlen($match[0]);

        return $match[0];
    }

    protected function expect(string $char): void
    {
        $this->skipWhitespaceAndComments();

        if (($this->contents[$this->position] ?? '') !== $char) {
            throw new InvalidArgumentException("Expected '{$char}' in Xcode project at offset {$this->position}");
        }

        $this->position++;
    }

    protected function skipWhitespaceAndComments(): void
    {
        $length = strlen($this->contents);

        while ($this->position < $length) {
            $char = $this->contents[$this->position];

            if (ctype_space($char)) {
                $this->position++;

                continue;
            }

            if ($char === '/' && ($this->contents[$this->position + 1] ?? '') === '*') {
                $close = strpos($this->contents, '*/', $this->position + 2);
                $this->position = $close === false ? $length : $close + 2;

                continue;
            }

            if ($char === '/' && ($this->contents[$this->position + 1] ?? '') === '/') {
                $close = strpos($this->contents, "\n", $this->position);
                $this->position = $close === false ? $length : $close + 1;

                continue;
            }

            return;
        }
    }
}
