<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use KirchDev\Pbac\Support\PbacConnection;

/** @internal */
trait UsesPbacConnection
{
    public function getConnectionName()
    {
        return parent::getConnectionName() ?? config('pbac.connection');
    }

    public function getConnection()
    {
        $connection = parent::getConnection();

        PbacConnection::assertName($this, $connection->getName());

        return $connection;
    }
}
