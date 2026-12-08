<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator;

/**
 * Writes the generated files, or checks that the ones on disk are the ones to generate.
 *
 * @internal
 */
final class Writer
{
    public function __construct(
        private readonly string $projectDir,
        private readonly string $outputDir,
        private readonly string $extension = 'php',
    ) {
    }

    /**
     * Writes the files that differ, and removes the generated files that are not among them.
     *
     * @param array<string, string> $files by path relative to the project root
     */
    public function write(array $files): void
    {
        foreach ($files as $path => $content) {
            $absolute = $this->projectDir.'/'.$path;
            $directory = \dirname($absolute);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException("could not create directory {$directory}.");
            }
            if (!is_file($absolute) || file_get_contents($absolute) !== $content) {
                if (false === file_put_contents($absolute, $content)) {
                    throw new \RuntimeException("could not write {$path}.");
                }
            }
        }
        foreach ($this->listGenerated() as $path) {
            if (!isset($files[$path])) {
                if (!unlink($this->projectDir.'/'.$path)) {
                    throw new \RuntimeException("could not remove {$path}.");
                }
                echo 'removed ', $path, "\n";
            }
        }
        echo \count($files), ' files generated in ', $this->outputDir, "\n";
    }

    /**
     * Says on the standard output whether the files on disk are the ones to generate.
     *
     * @param array<string, string> $files by path relative to the project root
     */
    public function check(array $files): int
    {
        $current = [];
        foreach ($this->listGenerated() as $path) {
            $current[$path] = (string) file_get_contents($this->projectDir.'/'.$path);
        }

        $problems = [];
        foreach ($files as $path => $content) {
            if (!isset($current[$path])) {
                $problems[] = "missing {$path}";
            } elseif ($current[$path] !== $content) {
                $problems[] = "out of date {$path}";
            }
        }
        foreach ($current as $path => $_) {
            if (!isset($files[$path])) {
                $problems[] = "stale {$path}";
            }
        }

        if ([] === $problems) {
            echo 'Generated schema is up to date (', \count($files), " files).\n";

            return 0;
        }

        echo "Generated schema is out of date; run `php tools/generate-schema.php` and commit the result:\n";
        foreach ($problems as $problem) {
            echo '  ', $problem, "\n";
        }

        return 1;
    }

    /**
     * The generated files on disk, by path relative to the project root.
     *
     * @return list<string>
     */
    public function listGenerated(): array
    {
        $dir = $this->projectDir.'/'.$this->outputDir;
        if (!is_dir($dir)) {
            return [];
        }
        $paths = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $this->extension === $file->getExtension()) {
                $paths[] = substr($file->getPathname(), \strlen($this->projectDir) + 1);
            }
        }
        sort($paths);

        return $paths;
    }
}
