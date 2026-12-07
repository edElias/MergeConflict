<?php
// MER-66: Read the saved Python forecast run (ADR-004; OD-07: a versioned JSON file).
// The Python combination (MER-65) writes data/forecast/cedar_hollow/combined_forecast.json
// to contract v1.1 (docs/forecast_interface.md). PHP only reads and validates it: it never
// trains or runs the model, never writes the file or the database, and does not combine the
// run with the app's own cash or planning records.
//
// getForecastRun() returns the whole validated run or a clear failure, never a partial or
// guessed result. Money is exact: every money string is parsed to integer cents without
// floats, and the run carries both forms (starting_cash = '21260160.02',
// starting_cash_cents = 2126016002), so no consumer needs float arithmetic.
//
// The fund_projections rows (source = 'dummy') are per-fund placeholders, not ML output;
// the ML forecast is organization-wide only.

const FORECAST_RUN_FILE = 'data/forecast/cedar_hollow/combined_forecast.json';
const FORECAST_SCHEMA_VERSION = '1.1';
const FORECAST_DOCUMENT = 'civicfunds.combined_forecast';
const FORECAST_HORIZON_DAYS = 30;
const FORECAST_WEEK_DAYS = [7, 7, 7, 7, 2];
const FORECAST_ITEM_KINDS = ['expected_inflow', 'commitment'];

// Required fields and their types, per object. 'money' is a string like "-1234.56";
// 'date' is a string YYYY-MM-DD.
const FORECAST_FIELDS = [
    'run' => [
        'schema_version' => 'string', 'document' => 'string', 'scenario' => 'string', 'simulated' => 'bool',
        'reference_date' => 'date', 'timezone' => 'string', 'horizon_days' => 'int', 'generated_at' => 'string',
        'currency' => 'string', 'dataset' => 'object', 'model' => 'object', 'starting_cash' => 'money',
        'weeks' => 'list', 'known_items' => 'list', 'overdue_items' => 'list', 'totals' => 'object',
    ],
    'dataset' => ['source_namespace' => 'string', 'version' => 'string', 'preparation_version' => 'string'],
    'model' => ['id' => 'string', 'version' => 'string', 'artifact_sha256' => 'string', 'interval_nominal_coverage' => 'string'],
    'week' => [
        'week' => 'int', 'first_day' => 'date', 'last_day' => 'date', 'days' => 'int',
        'known_inflows' => 'money', 'known_outflows' => 'money', 'ml_estimated_net' => 'money',
        'ml_estimated_net_lower' => 'money', 'ml_estimated_net_upper' => 'money',
        'ending_balance_known_only' => 'money', 'ending_balance_with_ml' => 'money',
        'ending_balance_with_ml_lower' => 'money', 'ending_balance_with_ml_upper' => 'money',
    ],
    'known_item' => [
        'planning_id' => 'string', 'kind' => 'string', 'fund_id' => 'string', 'name' => 'string',
        'amount' => 'money', 'effective_date' => 'date', 'week' => 'int',
    ],
    'overdue_item' => [
        'planning_id' => 'string', 'kind' => 'string', 'fund_id' => 'string', 'name' => 'string',
        'amount' => 'money', 'effective_date' => 'date',
    ],
    'totals' => [
        'known_inflows' => 'money', 'known_outflows' => 'money', 'ml_estimated_net' => 'money',
        'ending_balance_known_only' => 'money', 'ending_balance_with_ml' => 'money',
        'ending_balance_with_ml_lower' => 'money', 'ending_balance_with_ml_upper' => 'money',
    ],
];

const FORECAST_TYPE_NAMES = [
    'string' => 'a string', 'date' => 'a date string such as "2025-10-31"',
    'money' => 'a money string such as "1234.56"', 'bool' => 'true or false', 'int' => 'a whole number',
    'object' => 'an object', 'list' => 'an array',
];

// Why the saved run can't be used. $reason is a fixed code; $rule is the contract rule number
// for rule violations.
class ForecastRunInvalid extends Exception
{
    public function __construct(public readonly string $reason, string $message, public readonly ?int $rule = null)
    {
        parent::__construct($message);
    }
}

// Available:   ['available' => true, 'state' => 'available', 'reason' => null, 'rule' => null,
//               'message' => null, 'run' => [...the file's fields, plus <field>_cents for every money field]]
// Unavailable: ['available' => false, 'state' => 'unavailable', 'reason' => code, 'rule' => ?int,
//               'message' => 'Forecast unavailable: ...', 'run' => null]
// Reason codes: file_missing, file_unreadable, invalid_json, wrong_version, missing_field,
// wrong_type, unexpected_field, invalid_value, rule_violation.
function getForecastRun(?string $path = null): array
{
    $name = $path ?? FORECAST_RUN_FILE;
    $path ??= __DIR__ . '/../../' . FORECAST_RUN_FILE;

    try {
        $run = forecast_validate(forecast_decode($path, $name));
        return ['available' => true, 'state' => 'available', 'reason' => null, 'rule' => null, 'message' => null, 'run' => $run];
    } catch (ForecastRunInvalid $e) {
        return [
            'available' => false, 'state' => 'unavailable', 'reason' => $e->reason, 'rule' => $e->rule,
            'message' => 'Forecast unavailable: ' . $e->getMessage(), 'run' => null,
        ];
    }
}

function forecast_decode(string $path, string $name): object
{
    if (!file_exists($path)) {
        throw new ForecastRunInvalid('file_missing',
            "no saved forecast run was found at $name. Generate it with the Python forecast (see data/forecast/cedar_hollow/README.md).");
    }
    $json = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
    if ($json === false) {
        throw new ForecastRunInvalid('file_unreadable', "the saved forecast run at $name could not be read. Check that it is a file the web server may read.");
    }
    try {
        $doc = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new ForecastRunInvalid('invalid_json', "the saved forecast run at $name is not valid JSON ({$e->getMessage()}). Regenerate it.");
    }
    if (!is_object($doc)) {
        throw new ForecastRunInvalid('invalid_json', "the saved forecast run at $name is not a JSON object. Regenerate it.");
    }
    return $doc;
}

// Reads the fields of one object: checks presence and type, parses dates and money.
function forecast_fields(object $object, string $kind, string $where): array
{
    $out = [];
    foreach (FORECAST_FIELDS[$kind] as $key => $type) {
        $at = $where . $key;
        if (!property_exists($object, $key)) {
            throw new ForecastRunInvalid('missing_field', "the forecast file has no \"$at\" field.");
        }
        $value = $object->$key;
        $ok = match ($type) {
            'string', 'date', 'money' => is_string($value),
            'bool'   => is_bool($value),
            'int'    => is_int($value),
            'object' => is_object($value),
            'list'   => is_array($value),
        };
        if (!$ok) {
            throw new ForecastRunInvalid('wrong_type', "\"$at\" must be " . FORECAST_TYPE_NAMES[$type] . ', not ' . forecast_json_type($value) . '.');
        }
        if ($value === '') {
            throw new ForecastRunInvalid('invalid_value', "\"$at\" is empty.");
        }
        if ($type === 'date' && !forecast_is_date($value)) {
            throw new ForecastRunInvalid('invalid_value', "\"$at\" is \"$value\", which is not a calendar date written YYYY-MM-DD.");
        }
        $out[$key] = $value;
        if ($type === 'money') {
            $out[$key . '_cents'] = forecast_cents($value, $at);
        }
    }
    return $out;
}

// Reads each entry of a list as an object of the given kind.
function forecast_list(array $list, string $kind, string $where): array
{
    $out = [];
    foreach ($list as $i => $entry) {
        if (!is_object($entry)) {
            throw new ForecastRunInvalid('wrong_type', "\"{$where}[$i]\" must be an object, not " . forecast_json_type($entry) . '.');
        }
        $out[] = forecast_fields($entry, $kind, "{$where}[$i].");
    }
    return $out;
}

function forecast_json_type(mixed $value): string
{
    return match (true) {
        $value === null    => 'null',
        is_bool($value)    => 'true/false',
        is_int($value), is_float($value) => 'a JSON number',
        is_string($value)  => 'a string',
        is_array($value)   => 'an array',
        default            => 'an object',
    };
}

function forecast_is_date(string $value): bool
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

// "-1234.56" -> -123456, without floats. At most 15 digits before the point.
function forecast_cents(string $value, string $at): int
{
    if (preg_match('/^(-?)(\d{1,15})\.(\d{2})$/', $value, $m) !== 1) {
        throw new ForecastRunInvalid('invalid_value', "\"$at\" is \"$value\"; money must be written like \"1234.56\" or \"-1234.56\" (two decimals, no commas).");
    }
    $cents = (int) $m[2] * 100 + (int) $m[3];
    if ($m[1] === '-' && $cents === 0) {
        throw new ForecastRunInvalid('invalid_value', "\"$at\" is \"$value\"; zero must be written \"0.00\".");
    }
    return $m[1] === '-' ? -$cents : $cents;
}

// 123456 -> "1234.56", for messages.
function forecast_money(int $cents): string
{
    return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . sprintf('%02d', abs($cents) % 100);
}

function forecast_add_days(string $date, int $days): string
{
    return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify("$days days")->format('Y-m-d');
}

function forecast_rule(int $rule, string $message): ForecastRunInvalid
{
    return new ForecastRunInvalid('rule_violation', "$message (contract rule $rule).", $rule);
}

// Checks a decoded file against contract v1.1 and returns the run, or throws ForecastRunInvalid.
function forecast_validate(object $doc): array
{
    // Rule 1 first, so a file of another version is reported as such rather than as missing fields.
    $version = $doc->schema_version ?? null;
    $document = $doc->document ?? null;
    if ($version !== FORECAST_SCHEMA_VERSION || $document !== FORECAST_DOCUMENT) {
        throw new ForecastRunInvalid('wrong_version', 'the forecast file is document ' . json_encode($document)
            . ' version ' . json_encode($version) . '; CivicFunds reads "' . FORECAST_DOCUMENT . '" version "'
            . FORECAST_SCHEMA_VERSION . '". Regenerate the forecast, or update CivicFunds to read the new version.', 1);
    }
    $extra = array_diff(array_keys(get_object_vars($doc)), array_keys(FORECAST_FIELDS['run']));
    if ($extra !== []) {
        throw new ForecastRunInvalid('unexpected_field', 'the forecast file has fields that version 1.1 does not define: ' . implode(', ', $extra) . '.');
    }

    $run = forecast_fields($doc, 'run', '');
    $run['dataset'] = forecast_fields($doc->dataset, 'dataset', 'dataset.');
    $run['model'] = forecast_fields($doc->model, 'model', 'model.');
    $run['weeks'] = forecast_list($doc->weeks, 'week', 'weeks');
    $run['known_items'] = forecast_list($doc->known_items, 'known_item', 'known_items');
    $run['overdue_items'] = forecast_list($doc->overdue_items, 'overdue_item', 'overdue_items');
    $run['totals'] = forecast_fields($doc->totals, 'totals', 'totals.');

    if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2}):(\d{2})Z$/', $run['generated_at'], $m) !== 1
        || !forecast_is_date($m[1]) || $m[2] > 23 || $m[3] > 59 || $m[4] > 59) {
        throw new ForecastRunInvalid('invalid_value', "\"generated_at\" is \"{$run['generated_at']}\", which is not a UTC time written YYYY-MM-DDTHH:MM:SSZ.");
    }

    // Rules 2 and 3 (simulated is already known to be true/false, the reference date a real date).
    if ($run['currency'] !== 'USD') {
        throw forecast_rule(2, "the currency is \"{$run['currency']}\", not \"USD\"");
    }
    if ($run['horizon_days'] !== FORECAST_HORIZON_DAYS) {
        throw forecast_rule(3, "the horizon is {$run['horizon_days']} days, not " . FORECAST_HORIZON_DAYS);
    }

    // Rule 8.
    if (preg_match('/^[0-9a-f]{64}$/', $run['model']['artifact_sha256']) !== 1) {
        throw forecast_rule(8, 'model.artifact_sha256 is not 64 lowercase hexadecimal characters');
    }
    if (preg_match('/^0\.\d*[1-9]\d*$/', $run['model']['interval_nominal_coverage']) !== 1) {
        throw forecast_rule(8, "model.interval_nominal_coverage is \"{$run['model']['interval_nominal_coverage']}\", not a decimal between 0 and 1 such as \"0.80\"");
    }

    // Rules 4 and 5: five contiguous weeks covering reference date + 1 to + 30 days.
    $weeks = $run['weeks'];
    if (count($weeks) !== count(FORECAST_WEEK_DAYS)) {
        throw forecast_rule(4, 'the forecast has ' . count($weeks) . ' weeks, not ' . count(FORECAST_WEEK_DAYS));
    }
    $nextDay = forecast_add_days($run['reference_date'], 1);
    foreach ($weeks as $i => $w) {
        $n = $i + 1;
        if ($w['week'] !== $n) {
            throw forecast_rule(4, "entry $n of weeks is numbered week {$w['week']}");
        }
        if ($w['first_day'] !== $nextDay) {
            throw forecast_rule(4, "week $n starts on {$w['first_day']}; it should start on $nextDay, the day after "
                . ($n === 1 ? 'the reference date' : 'week ' . ($n - 1) . ' ends'));
        }
        $utc = new DateTimeZone('UTC'); // whole days, unaffected by daylight saving
        $span = (int) (new DateTimeImmutable($w['first_day'], $utc))->diff(new DateTimeImmutable($w['last_day'], $utc))->format('%r%a') + 1;
        if ($w['days'] !== $span || $w['days'] !== FORECAST_WEEK_DAYS[$i]) {
            throw forecast_rule(4, "week $n ({$w['first_day']} to {$w['last_day']}) says {$w['days']} days; it covers $span and should cover " . FORECAST_WEEK_DAYS[$i]);
        }
        $nextDay = forecast_add_days($w['last_day'], 1);
        if (!($w['ml_estimated_net_lower_cents'] <= $w['ml_estimated_net_cents'] && $w['ml_estimated_net_cents'] <= $w['ml_estimated_net_upper_cents'])) {
            throw forecast_rule(5, "week $n ML estimate {$w['ml_estimated_net']} is not between its lower bound {$w['ml_estimated_net_lower']} and upper bound {$w['ml_estimated_net_upper']}");
        }
        if (!($w['ending_balance_with_ml_lower_cents'] <= $w['ending_balance_with_ml_cents'] && $w['ending_balance_with_ml_cents'] <= $w['ending_balance_with_ml_upper_cents'])) {
            throw forecast_rule(5, "week $n ending balance with ML {$w['ending_balance_with_ml']} is not between its lower bound {$w['ending_balance_with_ml_lower']} and upper bound {$w['ending_balance_with_ml_upper']}");
        }
    }
    $lastDay = forecast_add_days($run['reference_date'], FORECAST_HORIZON_DAYS);
    if ($weeks[4]['last_day'] !== $lastDay) {
        throw forecast_rule(4, "week 5 ends on {$weeks[4]['last_day']}, not $lastDay (30 days after the reference date)");
    }

    // Rule 6, and the sign convention: item amounts are positive magnitudes.
    $seen = [];
    $inflows = $outflows = array_fill(1, 5, 0);
    foreach (['known_items' => $run['known_items'], 'overdue_items' => $run['overdue_items']] as $list => $items) {
        foreach ($items as $i => $item) {
            $at = "{$list}[$i] ({$item['planning_id']})";
            if (!in_array($item['kind'], FORECAST_ITEM_KINDS, true)) {
                throw forecast_rule(6, "$at has kind \"{$item['kind']}\"; it must be \"commitment\" or \"expected_inflow\"");
            }
            if (isset($seen[$item['planning_id']])) {
                throw forecast_rule(6, "planning ID {$item['planning_id']} appears more than once in known_items and overdue_items");
            }
            $seen[$item['planning_id']] = true;
            if ($item['amount_cents'] < 0) {
                throw new ForecastRunInvalid('invalid_value', "$at has amount {$item['amount']}; amounts are written as positive numbers (commitments decrease cash, expected inflows increase it).");
            }
            if ($list === 'overdue_items') {
                if ($item['effective_date'] > $run['reference_date']) {
                    throw forecast_rule(6, "overdue $at is dated {$item['effective_date']}, after the reference date {$run['reference_date']}");
                }
                continue;
            }
            $week = $weeks[$item['week'] - 1] ?? null;
            if ($week === null || $item['effective_date'] < $week['first_day'] || $item['effective_date'] > $week['last_day']) {
                throw forecast_rule(6, "$at is dated {$item['effective_date']} but is placed in week {$item['week']}"
                    . ($week === null ? ', which does not exist' : " ({$week['first_day']} to {$week['last_day']})"));
            }
            if ($item['kind'] === 'expected_inflow') {
                $inflows[$item['week']] += $item['amount_cents'];
            } else {
                $outflows[$item['week']] += $item['amount_cents'];
            }
        }
    }

    // Rule 7: exact arithmetic in cents. Overdue items are in no week and no total.
    $knownOnly = $run['starting_cash_cents'];
    $ml = 0;
    $sums = ['known_inflows' => 0, 'known_outflows' => 0, 'ml_estimated_net' => 0];
    foreach ($weeks as $i => $w) {
        $n = $i + 1;
        $knownOnly += $inflows[$n] - $outflows[$n];
        $ml += $w['ml_estimated_net_cents'];
        $expected = [
            'known_inflows' => [$inflows[$n], "the week's expected inflow items add up to"],
            'known_outflows' => [$outflows[$n], "the week's commitment items add up to"],
            'ending_balance_known_only' => [$knownOnly, 'starting cash plus known inflows minus known outflows to date is'],
            'ending_balance_with_ml' => [$knownOnly + $ml, 'the known-only balance plus ML estimates to date is'],
        ];
        foreach ($expected as $key => [$cents, $why]) {
            if ($w[$key . '_cents'] !== $cents) {
                throw forecast_rule(7, "week $n $key is {$w[$key]} but $why " . forecast_money($cents));
            }
        }
        foreach ($sums as $key => $sum) {
            $sums[$key] = $sum + $w[$key . '_cents'];
        }
    }
    $sums['ending_balance_known_only'] = $weeks[4]['ending_balance_known_only_cents'];
    $sums['ending_balance_with_ml'] = $weeks[4]['ending_balance_with_ml_cents'];
    $sums['ending_balance_with_ml_lower'] = $weeks[4]['ending_balance_with_ml_lower_cents'];
    $sums['ending_balance_with_ml_upper'] = $weeks[4]['ending_balance_with_ml_upper_cents'];
    foreach ($sums as $key => $cents) {
        if ($run['totals'][$key . '_cents'] !== $cents) {
            throw forecast_rule(7, "totals.$key is {$run['totals'][$key]} but the five weeks give " . forecast_money($cents));
        }
    }

    return $run;
}
