<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Fixtures\Ivanti;

if (!defined('GLPI_TMP_DIR')) {
    define('GLPI_TMP_DIR', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ivanti-test-' . bin2hex(random_bytes(6)));
    mkdir(GLPI_TMP_DIR, 0700);
    register_shutdown_function(static function (): void {
        rmdir(GLPI_TMP_DIR);
    });
}
$GLOBALS['CFG_GLPI']['document_max_size'] = 1;

/** Minimal native storage API for the offline import/replay test. */
abstract class Item
{
    public array $fields = [];
    public function getID(): int
    {
        return $this->fields['id'] ?? 0;
    }
    public function getFromDB(int $id): bool
    {
        $this->fields = static::$rows[$id] ?? [];
        return $this->fields !== [];
    }
    public function getFromDBByCrit(array $criteria): bool
    {
        foreach (static::$rows as $row) {
            if (array_intersect_assoc($criteria, $row) === $criteria) {
                $this->fields = $row;
                return true;
            }
        }
        return false;
    }
    public function add(array $input): int
    {
        $id = count(static::$rows) + 1;
        static::$rows[$id] = ['id' => $id] + $input;
        return $id;
    }
}
final class TestTicket extends Item
{
    public static array $rows = [];
}
final class TestFollowup extends Item
{
    public static array $rows = [];
}
final class TestRelation extends Item
{
    public static array $rows = [];
}
final class TestDocument extends Item
{
    public static array $rows = [];
    public static function isValidDoc(string $filename): bool
    {
        return str_ends_with($filename, '.txt');
    }
}
/** The GLPI runtime provides symfony/mime; pure plugin tests only need the text mapping. */
final class TestMimeTypes
{
    public static function getDefault(): self
    {
        return new self();
    }
    public function getMimeTypes(string $extension): array
    {
        return $extension === 'txt' ? ['text/plain'] : [];
    }
}
final class TestToolbox
{
    public static array $ivantiReports = [];

    public static function logInFile(string $name, string $text, bool $force, bool $output): bool
    {
        if ($name !== 'uxconnector-ivanti' || !$force || $output) {
            throw new \LogicException('Unexpected log configuration.');
        }
        self::$ivantiReports[] = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        return true;
    }
}
foreach ([
    'Toolbox' => TestToolbox::class,
    'Ticket' => TestTicket::class, 'ITILFollowup' => TestFollowup::class, 'Document' => TestDocument::class,
    'Document_Item' => TestRelation::class, 'Symfony\Component\Mime\MimeTypes' => TestMimeTypes::class,
] as $target => $fixture) {
    if (!class_exists($target, false)) {
        class_alias($fixture, $target);
    }
}
