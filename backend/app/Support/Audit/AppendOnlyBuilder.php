<?php

namespace App\Support\Audit;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Query builder for records that are only ever added (audit entries, payment reviews). Model
 * events do not fire for mass updates and deletes, so those are refused here too.
 *
 * This is an application-level control. It does not stop code that uses the database facade or
 * a database client directly; see the implementation report for the database-level options.
 */
class AppendOnlyBuilder extends Builder
{
    private function refuse(): never
    {
        throw new LogicException($this->getModel() instanceof \App\Models\PaymentReview
            ? 'Payment reviews cannot be changed or deleted.'
            : 'Audit records cannot be changed or deleted.');
    }

    public function update(array $values)
    {
        $this->refuse();
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $this->refuse();
    }

    public function delete()
    {
        $this->refuse();
    }

    public function forceDelete()
    {
        $this->refuse();
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->refuse();
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->refuse();
    }

    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['truncate', 'updateorinsert', 'insertusing'], true)) {
            $this->refuse();
        }

        return parent::__call($method, $parameters);
    }
}
