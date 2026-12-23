<?php

namespace Native\Mobile\Edge;

/**
 * A path that turns into others along with a `SharedValue`. Made by
 * `SharedValue::interpolatePaths()`, for the `:d` of a `<native:path>`.
 */
final class SharedPath
{
    /** @var list<VectorPath> With the same commands in each. */
    private readonly array $paths;

    /**
     * @param  list<float>  $input  rising
     * @param  list<VectorPath>  $paths  one for each input stop
     *
     * @internal
     */
    public function __construct(
        private readonly SharedValue $value,
        private readonly array $input,
        array $paths,
    ) {
        $this->paths = VectorPath::alike($paths);
    }

    /** The path for the number PHP has. */
    public function value(): VectorPath
    {
        $v = $this->value->value();
        $last = count($this->input) - 1;

        if ($v <= $this->input[0]) {
            return $this->paths[0];
        }

        for ($i = 1; $i <= $last; $i++) {
            if ($v <= $this->input[$i]) {
                $t = ($v - $this->input[$i - 1]) / ($this->input[$i] - $this->input[$i - 1]);

                return $this->paths[$i]->with(array_map(
                    fn (float $from, float $to) => $from + $t * ($to - $from),
                    $this->paths[$i - 1]->numbers(),
                    $this->paths[$i]->numbers(),
                ));
            }
        }

        return $this->paths[$last];
    }

    /** @return list<VectorPath> */
    public function paths(): array
    {
        return $this->paths;
    }

    /**
     * What goes along with the path. Keep it in step with `SharedValuePath`
     * in Swift and Kotlin.
     *
     * @return array{d_sv: string, d_stops: string, d_paths: string}
     */
    public function props(): array
    {
        return [
            'd_sv' => (string) $this->value,
            'd_stops' => implode(',', $this->input),
            'd_paths' => implode('|', $this->paths),
        ];
    }
}
