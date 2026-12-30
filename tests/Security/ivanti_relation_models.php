<?php

declare(strict_types=1);

/** In-memory stand-ins used only by the isolated relation tests. */
class IvantiTestModel extends CommonDBTM
{
    public static array $rows = [];
    public array $fields = [];

    public function getID(): int
    {
        return $this->fields['id'];
    }

    public static function getType(): string
    {
        return static::class;
    }

    public function isRecursive(): bool
    {
        return !empty($this->fields['is_recursive']);
    }

    public function getFromDB(int $id): bool
    {
        $this->fields = self::$rows[static::class][$id] ?? [];
        return $this->fields !== [];
    }

    public function find(array $query, array $order, int $limit): array
    {
        return array_filter(self::$rows[static::class] ?? [], static fn (array $row) => array_diff_assoc($query, $row) === []);
    }

    public function update(array $input): bool
    {
        $this->fields = array_replace($this->fields, $input);
        return true;
    }

    public function add(array $input): int
    {
        $id = count(self::$rows[static::class] ?? []) + 1;
        self::$rows[static::class][$id] = $input;
        return $id;
    }
}

class Group_User extends IvantiTestModel
{
}
class Group_Ticket extends IvantiTestModel
{
}
class Item_Ticket extends IvantiTestModel
{
}
class Ticket_User extends IvantiTestModel
{
}
class Ticket extends IvantiTestModel
{
}
class ITILCategory extends IvantiTestModel
{
}
class Group extends IvantiTestModel
{
}
class User extends IvantiTestModel
{
}
class Computer extends IvantiTestModel
{
}
class Profile_User
{
    public static function getUserEntities(int $userId, bool $recursive): array
    {
        return [3];
    }
}
class CommonITILActor
{
    public const REQUESTER = 1;
    public const ASSIGN = 2;
}
