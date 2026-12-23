<?php

namespace App\Console\Commands;

use App\Services\TelegramBroadcast\{BroadcastQueue, BroadcastReport, BroadcastWorker};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ProcessTelegramBroadcasts extends Command
{
    protected $signature = 'telegram:broadcast-work {--prune} {--status= : Show a campaign result without sending}';
    protected $description = 'Process pending Telegram broadcasts outside the panel queue';

    public function handle(BroadcastWorker $worker): int
    {
        if (($id = $this->option('status')) !== null) {
            if (!preg_match('/^[1-9][0-9]*$/D', (string) $id) || !($campaign = DB::table(BroadcastQueue::CAMPAIGNS)->find($id))) {
                $this->error('Telegram broadcast not found.');
                return self::FAILURE;
            }
            $counts = DB::table(BroadcastQueue::RECIPIENTS)->where('broadcast_id', $campaign->id)
                ->selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state');
            $this->line(json_encode([
                'id' => $campaign->id, 'audience' => $campaign->audience,
                'state' => $campaign->finished_at ? 'finished' : 'queued', 'recipients' => $counts,
                'result_counts' => $campaign->result_counts ? json_decode($campaign->result_counts, true, flags: JSON_THROW_ON_ERROR) : null,
            ], JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            // Keep a compact deduplication receipt after deleting old recipient rows.
            DB::table(BroadcastQueue::CAMPAIGNS)->where('finished_at', '<', time() - 30 * 86400)
                ->where('prepared', true)->select('id', 'result_counts')->chunkById(100, function ($rows) {
                    DB::transaction(function () use ($rows) {
                        foreach ($rows as $row) {
                            if ($row->result_counts === null) {
                                DB::table(BroadcastQueue::CAMPAIGNS)->where('id', $row->id)->whereNull('result_counts')->update([
                                    'result_counts' => json_encode(BroadcastReport::counts((int) $row->id), JSON_THROW_ON_ERROR),
                                ]);
                            }
                        }
                        $ids = $rows->pluck('id');
                        DB::table(BroadcastQueue::RECIPIENTS)->whereIn('broadcast_id', $ids)->delete();
                        DB::table(BroadcastQueue::CAMPAIGNS)->whereIn('id', $ids)->update(['prepared' => false]);
                    });
                });
        } else {
            $worker->run();
        }
        return self::SUCCESS;
    }
}
