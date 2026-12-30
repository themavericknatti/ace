<?php

namespace Ace;

use PDOStatement;

class TrackedPDOStatement extends PDOStatement
{
    private Database $database;

    protected function __construct(Database $database)
    {
        $this->database = $database;
    }

    public function execute(?array $params = null): bool
    {
        $startedAt = hrtime(true);
        $success = false;

        try {
            $success = $params === null
                ? parent::execute()
                : parent::execute($params);
            return $success;
        } finally {
            $this->database->recordQuery(
                (string) $this->queryString,
                max(0, hrtime(true) - $startedAt) / 1_000_000,
                $success
            );
        }
    }
}