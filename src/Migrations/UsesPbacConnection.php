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
        $name = $this->getConnection();
        $default = DB::getDefaultConnection();

        // Laravel runs migrations for a pooled PostgreSQL connection on its direct endpoint.
        return DB::connection($name !== null && $default === $name.'::direct' ? $default : $name);
    }

    private function schema(): Builder
    {
        return $this->database()->getSchemaBuilder();
    }
}
