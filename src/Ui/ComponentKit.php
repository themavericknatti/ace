<?php

namespace Ace\Ui;

use InvalidArgumentException;
use RuntimeException;

final class ComponentKit
{
    /** @var string[] */
    private const VARIANTS = ['ace', 'bootstrap', 'tailwind'];

    /** @return string[] */
    public static function variants(): array
    {
        return self::VARIANTS;
    }

    /**
     * Install the selected starter components without replacing project files by default.
     *
     * @return array{installed: string[], skipped: string[]}
     */
    public static function install(string $projectRoot, string $variant = 'ace', bool $force = false): array
    {
        $variant = strtolower(trim($variant));
        if (!in_array($variant, self::VARIANTS, true)) {
            throw new InvalidArgumentException(
                'Unknown UI component variant. Choose ace, bootstrap, or tailwind.'
            );
        }

        $projectRoot = rtrim($projectRoot, '/\\');
        if ($projectRoot === '' || !is_dir($projectRoot)) {
            throw new InvalidArgumentException('The project root must be an existing directory.');
        }
        $templates = ComponentKitTemplates::for($variant);
        if ($templates === []) {
            throw new RuntimeException("No UI component templates were found for the '{$variant}' variant.");
        }

        $result = ['installed' => [], 'skipped' => []];
        foreach ($templates as $templatePath => $contents) {
            $isStylesheet = $templatePath === 'ace-ui.css';
            $relative = $isStylesheet
                ? 'public/assets/css/ace-ui.css'
                : 'views/components/ui/' . basename($templatePath);
            $destination = $projectRoot . '/' . $relative;
            if (is_link($destination)) {
                throw new RuntimeException("Refusing to install a UI component through a symbolic link: {$relative}");
            }
            if (is_file($destination) && !$force) {
                $result['skipped'][] = $relative;
                continue;
            }
            if (file_exists($destination) && !is_file($destination)) {
                throw new RuntimeException("A directory already exists where a UI component file should be: {$relative}");
            }

            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException("Unable to create UI component directory: {$directory}");
            }
            if (file_put_contents($destination, $contents, LOCK_EX) === false) {
                throw new RuntimeException("Unable to install UI component file: {$relative}");
            }

            $result['installed'][] = $relative;
        }

        return $result;
    }
}