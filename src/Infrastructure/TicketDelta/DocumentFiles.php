<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Publish a verified content-addressed GLPI file before committing its database links. */
final class DocumentFiles
{
    private readonly string $source;
    private readonly string $target;

    public function __construct(string $source, string $target)
    {
        $this->source = realpath($source) ?: throw new \RuntimeException('Source document directory is unavailable.');
        $this->target = realpath($target) ?: throw new \RuntimeException('Target document directory is unavailable.');
        $a = stat($this->source);
        $b = stat($this->target);
        if (!is_dir($this->source) || !is_dir($this->target) || ($a['dev'] === $b['dev'] && $a['ino'] === $b['ino'])) {
            throw new \RuntimeException('Source and target require separate document directories.');
        }
    }

    public function transfer(array $document, bool $verifyOnly): void
    {
        $id = (int) $document['id'];
        $path = (string) $document['filepath'];
        if ($path === '') {
            if (empty($document['link']) && (!empty($document['filename']) || !empty($document['sha1sum']))) {
                throw new \RuntimeException("Missing storage path for document #$id.");
            }
            return;
        }
        $sha = strtolower((string) $document['sha1sum']);
        if (!preg_match('~^([A-Za-z0-9_-]+)/([a-f0-9]{2})/([a-f0-9]{38})\.([A-Za-z0-9_-]+)$~Di', $path, $parts)
            || $parts[1] !== $parts[4] || strtolower($parts[2] . $parts[3]) !== $sha) {
            throw new \RuntimeException("Unsupported storage path or SHA-1 for document #$id.");
        }
        $source = $this->source . '/' . $path;
        if (realpath($source) !== $source || !is_file($source)) {
            throw new \RuntimeException("Source file unavailable for document #$id.");
        }
        $dir = $this->target;
        foreach ([$parts[1], $parts[2]] as $component) {
            $dir .= '/' . $component;
            if (!$verifyOnly && !is_dir($dir) && !mkdir($dir, 0750) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create storage directory for document #$id.");
            }
            if (realpath($dir) !== $dir || !is_dir($dir)) {
                throw new \RuntimeException("Invalid target storage directory for document #$id.");
            }
        }
        $target = $this->target . '/' . $path;
        if (is_link($target)) {
            throw new \RuntimeException("Invalid target file for document #$id.");
        }
        if (is_file($target)) {
            if (sha1_file($target) !== $sha || sha1_file($source) !== $sha) {
                throw new \RuntimeException("File checksum mismatch for document #$id.");
            }
            return;
        }
        if ($verifyOnly) {
            throw new \RuntimeException("Missing target file for document #$id.");
        }
        $temp = tempnam($dir, '.uxc-');
        if ($temp === false || dirname($temp) !== $dir) {
            throw new \RuntimeException("Cannot stage document #$id.");
        }
        try {
            if (!copy($source, $temp) || sha1_file($temp) !== $sha || !chmod($temp, 0640) || !link($temp, $target)) {
                throw new \RuntimeException("Cannot publish verified content for document #$id.");
            }
        } finally {
            unlink($temp);
        }
    }
}
