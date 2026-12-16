<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Both native mysqli and GLPI's configured primary DB expose mysqli prepared statements. */
final class CloneDatabase
{
    public function __construct(private readonly \mysqli|\DBmysql $db)
    {
    }

    private function execute(string $sql, array $params): \mysqli_stmt
    {
        $statement = $this->db->prepare($sql);
        if (!$statement) {
            throw new \RuntimeException('Ticket delta database statement could not be prepared.');
        }
        if (!$statement->execute($params)) {
            throw new \RuntimeException(sprintf('Ticket delta database operation failed (SQL %d).', $statement->errno));
        }
        return $statement;
    }

    public function rows(string $sql, array $params = []): array
    {
        return $this->execute($sql, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function scalar(string $sql, array $params = []): mixed
    {
        $row = $this->execute($sql, $params)->get_result()->fetch_row();
        return $row[0] ?? null;
    }

    public function write(string $sql, array $params = []): int
    {
        return (int) $this->execute($sql, $params)->insert_id;
    }

    public static function identifier(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
            throw new \RuntimeException('Unsupported GLPI column name.');
        }
        return "`$name`";
    }

    public function identity(): array
    {
        return $this->rows('SELECT @@hostname AS host, @@port AS port, DATABASE() AS db')[0];
    }
}
