<?php

namespace App\Models;

class Measurement extends Base
{
    /** Older rows stored body weight as "weight". Keep one public name everywhere. */
    public static function canonicalMetric(string $metric): string
    {
        return in_array(strtolower(trim($metric)), ['weight', 'body weight', 'body_weight'], true) ? 'Body weight' : trim($metric);
    }

    public function setMetricAttribute(string $value): void
    {
        $this->attributes['metric'] = self::canonicalMetric($value);
    }

    public function getMetricAttribute(?string $value): string
    {
        return self::canonicalMetric($value ?? '');
    }

    protected $casts = ['measured_on' => 'date:Y-m-d'];
}
