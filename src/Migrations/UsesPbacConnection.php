<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Migrations;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;

/** @internal */
trait UsesPbacConnection
{
    public function getConnection()
    {
        return config('pbac.connection') ?? parent::getConnection();
    }

    private function database(): Connection
    {
        return DB::connection($this->getConnection());
    }

    private function schema(): Builder
    {
        return $this->database()->getSchemaBuilder();
    }
}
