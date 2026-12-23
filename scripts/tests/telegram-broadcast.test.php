<?php

// Deterministic transport and persistence fixtures. No Laravel boot or Telegram calls.
namespace App\Support {
    class JalaliDateFormatter
    {
        public static function forTelegram(int $time, string $format): string { return (string) $time; }
        public static function persianDigits(string $value): string
        {
            return strtr($value, array_combine(str_split('0123456789'), ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹']));
        }
    }
}

namespace Illuminate\Support\Facades {
    class DB
    {
        public static array $tables = [];

        public static function table(string $table): \Illuminate\Database\Query\Builder
        {
            return new \Illuminate\Database\Query\Builder($table);
        }

        public static function transaction(callable $run, int $attempts = 1): mixed
        {
            $before = self::$tables;
            try {
                return $run();
            } catch (\Throwable $error) {
                self::$tables = $before;
                throw $error;
            }
        }
    }
}

namespace Illuminate\Support {
    class Str
    {
        public static function uuid(): string { return bin2hex(random_bytes(16)); }
    }
}

namespace Illuminate\Database\Query {
    use Illuminate\Support\Facades\DB;

    class Builder
    {
        private array $rules = [];
        private array $orders = [];
        private int $limit = PHP_INT_MAX;
        private string $selection = '';
        private int $campaign;

        public function __construct(private string $table) {}

        public function where(string|callable $key, mixed $op = null, mixed $value = null): self
        {
            if (is_callable($key)) {
                $child = new self($this->table);
                $key($child);
                $this->rules[] = $child->matches(...);
                return $this;
            }
            if (func_num_args() === 2) {
                [$op, $value] = ['=', $op];
            }
            $this->rules[] = static fn (array $row) => match ($op) {
                '=' => ($row[$key] ?? null) == $value,
                '<>' => ($row[$key] ?? null) != $value,
                '<=' => $row[$key] <= $value,
                '>=' => $row[$key] >= $value,
                '>' => $row[$key] > $value,
                default => throw new \LogicException($op),
            };
            return $this;
        }

        public function orWhere(string $key, mixed $op, mixed $value = null): self
        {
            $previous = $this->rules;
            $this->rules = [];
            func_num_args() === 2 ? $this->where($key, $op) : $this->where($key, $op, $value);
            $next = $this->rules[0];
            $this->rules = [static fn ($row) => $previous[0]($row) || $next($row)];
            return $this;
        }

        public function orWhereNotNull(string $key): self { return $this->orWhere($key, '<>', null); }
        public function whereIn(string $key, array $values): self
        {
            $this->rules[] = static fn ($row) => in_array($row[$key] ?? null, $values, true);
            return $this;
        }
        public function latest(string $key): self { return $this->orderByDesc($key); }

        public function whereNull(string $key): self { return $this->where($key, null); }
        public function whereNotNull(string $key): self { return $this->where($key, '<>', null); }
        public function whereKey(int $id): self { return $this->where('id', $id); }
        public function lockForUpdate(): self { return $this; }
        public function distinct(): self { return $this; }
        public function orderBy(string $key): self { $this->orders[] = [$key, 1]; return $this; }
        public function orderByDesc(string $key): self { $this->orders[] = [$key, -1]; return $this; }
        public function limit(int $limit): self { $this->limit = $limit; return $this; }
        public function select(string $column): self { $this->selection = $column; return $this; }
        public function selectRaw(string $sql, array $bindings = []): self { if ($bindings) $this->campaign = $bindings[0]; return $this; }
        public function groupBy(string $key): self { return $this; }
        public function when(bool $test, callable $condition): self { if ($test) $condition($this); return $this; }
        public function max(string $column): mixed { return max([0, ...array_column(DB::$tables[$this->table] ?? [], $column)]); }
        public function first(array $columns = []): ?object { return $this->get()[0] ?? null; }
        public function exists(): bool { return $this->first() !== null; }
        public function value(string $key): mixed { return $this->first()->$key ?? null; }

        public function pluck(string $column, string $key): \ArrayObject
        {
            return new class(array_count_values(array_map(fn ($row) => $row->$key, $this->get()))) extends \ArrayObject {
                public function all(): array { return $this->getArrayCopy(); }
            };
        }

        public function get(): array
        {
            $rows = array_values(array_filter(DB::$tables[$this->table] ?? [], $this->matches(...)));
            usort($rows, function ($a, $b) {
                foreach ($this->orders as [$key, $direction]) {
                    $order = $a[$key] <=> $b[$key];
                    if ($order) return $direction * $order;
                }
                return 0;
            });
            return array_map(fn ($row) => (object) $row, array_slice($rows, 0, $this->limit));
        }

        public function update(array $values): int
        {
            $count = 0;
            foreach (DB::$tables[$this->table] ?? [] as $id => $row) {
                if ($this->matches($row)) {
                    DB::$tables[$this->table][$id] = array_replace($row, $values);
                    ++$count;
                }
            }
            return $count;
        }

        public function insertGetId(array $row): int
        {
            $id = count(DB::$tables[$this->table] ?? []) + 1;
            DB::$tables[$this->table][$id] = $row + [
                'id' => $id, 'lease_until' => 0, 'lease_owner' => null, 'prepared' => false, 'outages' => 0, 'result_counts' => null,
            ];
            return $id;
        }

        public function insertOrIgnore(array $row): void
        {
            DB::$tables[$this->table][$row['bot_key']] ??= $row;
        }

        public function insertUsing(array $columns, self $source): void
        {
            $chats = array_unique(array_map(fn ($row) => $row->{$source->selection}, $source->get()));
            foreach ($chats as $chat) {
                $this->insertGetId(['chat_id' => $chat, 'broadcast_id' => $source->campaign, 'state' => 'pending', 'attempts' => 0]);
            }
        }

        private function matches(array $row): bool
        {
            foreach ($this->rules as $rule) {
                if (!$rule($row)) return false;
            }
            return true;
        }
    }
}

namespace App\Models {
    class UserBotSession
    {
        public int $id = 1;
        public function newQuery(): \Illuminate\Database\Query\Builder
        {
            return \Illuminate\Support\Facades\DB::table('user_bot_sessions');
        }
    }
    class PanelBotSession {}
    class UserBotSetting
    {
        public static function whereKey(int $id): \Illuminate\Database\Query\Builder
        {
            return \Illuminate\Support\Facades\DB::table('user_bot_settings')->where('id', $id);
        }
    }
}

namespace {
    use App\Models\UserBotSession;
    use App\Services\TelegramBroadcast\{BroadcastQueue, BroadcastReport, BroadcastWorker, TelegramSend};
    use Illuminate\Support\Facades\DB;

    $root = dirname(__DIR__, 2);
    foreach (['BroadcastQueue', 'BroadcastReport', 'TelegramSend', 'BroadcastWorker'] as $name) {
        require "$root/app/Services/TelegramBroadcast/$name.php";
    }

    function check(bool $valid, string $name): void
    {
        if (!$valid) throw new \RuntimeException($name);
    }

    final class Transport extends TelegramSend
    {
        public array $calls = [];
        public array $answers = [];
        public $onSend = null;

        public function send(string $token, string $method, array $data): array
        {
            $this->calls[] = [$method, $data];
            if ($this->onSend) {
                ($this->onSend)();
            }
            return array_shift($this->answers) ?? ['state' => 'sent', 'message_id' => 123];
        }
    }

    $queue = new BroadcastQueue;
    $session = new UserBotSession;
    $transport = new Transport;
    $worker = new BroadcastWorker($transport);
    $token = 'fixture-token';

    DB::$tables['user_bot_settings'][1] = ['id' => 1, 'bot_token' => $token];
    DB::$tables['user_bot_sessions'] = [
        1 => ['id' => 1, 'setting_id' => 1, 'telegram_chat_id' => '501', 'state' => 'waiting'],
        2 => ['id' => 2, 'setting_id' => 1, 'telegram_chat_id' => '502'],
        3 => ['id' => 3, 'setting_id' => 1, 'telegram_chat_id' => '503'],
        4 => ['id' => 4, 'setting_id' => 1, 'telegram_chat_id' => '504'],
        5 => ['id' => 5, 'setting_id' => 2, 'telegram_chat_id' => '605'],
    ];

    $enqueue = fn ($message, $update) => $queue->webhook($token, 'users', 1, $session, 'waiting',
        ['state' => 'manager'], '501', $message, $update, ['keyboard' => []]);
    check($enqueue(6, 100) === 'queued', 'webhook accepted');
    check(DB::$tables['user_bot_sessions'][1]['state'] === 'manager', 'manager slot consumed in transaction');
    check($enqueue(6, 100) === 'duplicate' && !$transport->calls, 'replayed webhook has no Telegram requests');
    check($enqueue(7, 100) === 'duplicate', 'duplicate update id');
    check($queue->panel($token, 'users', 1, 'concurrent', '501', 'A') === null, 'same bot rejects concurrent campaign');
    DB::$tables['user_bot_sessions'][6] = ['id' => 6, 'setting_id' => 1, 'telegram_chat_id' => '506'];

    // Re-enter the actual worker while its first Telegram request is in flight.
    $transport->onSend = fn () => $worker->run(1);
    $transport->answers = [
        ['state' => 'sent', 'message_id' => 1],
        TelegramSend::outcome(429, ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 40]]),
    ];
    $worker->run(1);
    $campaigns = &DB::$tables[BroadcastQueue::CAMPAIGNS];
    $recipients = &DB::$tables[BroadcastQueue::RECIPIENTS];
    check(count($transport->calls) === 2 && $transport->calls[0] === ['copyMessage', [
        'chat_id' => '502', 'from_chat_id' => '501', 'message_id' => 6,
    ]], 'exclusive lease, copy media unchanged, bot audience preserved');
    check($recipients[1]['state'] === 'sent' && $recipients[2]['state'] === 'pending'
        && $campaigns[1]['available_at'] >= time() + 40, '429 sleeps for provider retry_after');
    $worker->run(1);
    check(count($transport->calls) === 2, 'no early retry');

    // Simulate a process killed after claiming the next recipient.
    $campaigns[1]['available_at'] = 0;
    $campaigns[1]['lease_owner'] = 'killed';
    $campaigns[1]['lease_until'] = time() - 1;
    $recipients[2]['state'] = 'sending';
    $transport->answers = [TelegramSend::outcome(403, ['ok' => false, 'error_code' => 403])];
    $worker->run(1);
    check($recipients[1]['state'] === 'sent' && $recipients[2]['state'] === 'uncertain'
        && $recipients[3]['state'] === 'blocked', 'restart never resends sent or ambiguous recipients');
    check(count($recipients) === 3 && $campaigns[1]['finished_at'] !== null, 'unique recipient selection and completion');
    check(count($transport->calls) === 4 && $transport->calls[2][1]['chat_id'] === '504', 'only unstarted recipient and manager notice remain');

    $job = $queue->panel($token, 'users', 1, 'panel text', '501', 'panel-request');
    check($job === $queue->panel($token, 'users', 1, 'panel text', '501', 'panel-request'), 'panel request key is idempotent');
    $transport->answers = [['state' => 'uncertain', 'error' => 'connection', 'pause' => true]];
    $worker->run(1);
    $jobRows = array_values(array_filter($recipients, fn ($row) => $row['broadcast_id'] === $job));
    check($jobRows[0]['state'] === 'uncertain' && $jobRows[1]['state'] === 'pending'
        && $campaigns[$job]['available_at'] > time(), 'network outage pauses and keeps later recipients pending');
    $campaigns[$job]['available_at'] = 0;
    $transport->answers = [TelegramSend::outcome(429, ['ok' => false, 'error_code' => 429])];
    $worker->run(1);
    $campaigns[$job]['available_at'] = 0;
    $worker->run(1);
    $jobRows = array_values(array_filter($recipients, fn ($row) => $row['broadcast_id'] === $job));
    check($jobRows[0]['state'] === 'uncertain' && $jobRows[1]['state'] === 'sent' && $jobRows[1]['attempts'] === 2,
        'only explicit rate rejection can be retried');
    check(TelegramSend::outcome(502, null)['state'] === 'uncertain', 'gateway response cannot prove non-delivery');
    check(TelegramSend::outcome(400, ['ok'=>false, 'description'=>'Bad Request: message to copy not found'])['stop'],
        'removed media source stops the rest of the campaign');
    check(TelegramSend::connectionOutcome(new \RuntimeException('timeout'))['state'] === 'uncertain',
        'unclassified connection failure is never retransmitted');

    for ($id = 7; $id <= 5006; $id++) {
        DB::$tables['user_bot_sessions'][$id] = ['id'=>$id,'setting_id'=>1,'telegram_chat_id'=>(string) (10000 + $id)];
    }
    $large = $queue->panel($token, 'users', 1, 'large campaign', '501', null);
    $transport->answers = [TelegramSend::outcome(429, ['ok'=>false, 'parameters'=>['retry_after'=>40]])];
    $worker->run(1);
    check(count(array_filter($recipients, fn ($row) => $row['broadcast_id'] === $large)) === 5004,
        '5000 additional sessions are each recorded, without loading them into the send batch');
    $report = new BroadcastReport;
    check($report->latest($token, 2, false)['campaign'] === null, 'a different settings owner sees no campaign details');
    $current = $report->latest($token, 1, false);
    check($current['busy'] && $current['campaign']['id'] === $large && $current['campaign']['counts'] === null
        && str_contains($current['campaign']['message'], 'در حال انجام است'), 'latest campaign replaces completed report immediately');
    check(str_contains($queue->webhookReply('queued', '501', [], true)['text'], 'به نمایندگان'), 'partner progress wording');
    foreach ($recipients as $i=>$recipient) {
        if ($recipient['broadcast_id'] === 1) unset($recipients[$i]);
    }
    $campaigns[1]['prepared'] = false;
    unset($campaigns[$large], $campaigns[$job]);
    $completed = $report->latest($token, 1, false)['campaign'];
    check($completed['counts'] === ['total' => 3, 'sent' => 1, 'failed' => 1, 'uncertain' => 1], 'structured report keeps all final counters');
    check($completed['created_at'] && $completed['finished_at'] && str_contains($completed['message'], 'کل گیرندگان: ۳ نفر')
        && str_contains($completed['message'], 'نتیجه نامشخص: ۱ نفر'), 'durable report survives pruning, with both dates');
    echo "PASS: scoped status, progress, final counts and archived summary.\n";
    echo "PASS: duplicate updates, concurrent campaign and worker, durable restart, 429, network ambiguity, blocked recipient and copy payload.\n";
}
