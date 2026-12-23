<?php

namespace App\Services\Store;

use App\Services\CryptoRateService;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Validation\ValidationException;

final class StorePricing
{
    public static function scale(int $amount, int $from, int $to): int
    {
        Store::check($from > 0 && $to > 0 && $amount >= 0, 'مبنای قیمت معتبر نیست.');
        if ($from === $to || !$amount) return $amount;
        $step = $from * 1000;
        $result = intdiv($amount * $to + $step - 1, $step) * 1000;
        Store::check($result <= 2000000000, 'مبلغ محصول یا یکی از تعرفه‌های ربات از سقف مجاز بیشتر می‌شود.');
        return $to < $from ? min($amount, $result) : $result;
    }

    public static function applyCost(object $model, int $cost): void
    {
        if ($cost === (int)$model->cost) return;
        $prices = DB::table('store_prices')->where('model_id', $model->id);
        foreach ((clone $prices)->orderBy('setting_id')->lockForUpdate()->get() as $row) {
            $basis = $row->basis_cost ?: ($row->cost ?: $model->cost);
            $amount = $row->basis_price ?? $row->price;
            $price = self::scale($amount, $basis, $cost);
            (clone $prices)->where('setting_id', $row->setting_id)->update([
                'basis_cost'=>$basis, 'basis_price'=>$amount, 'cost'=>$cost, 'price'=>$price,
                'enabled'=>$row->enabled && $row->cost == $model->cost && $price > 0,
            ]);
        }
        DB::table('store_models')->where('id', $model->id)->update(['cost'=>$cost, 'updated_at'=>now()]);
    }

    public static function basis(?object $model, int $cost, ?string $mode, ?int $quote): array
    {
        $wasLinked = isset($model->fx_rate);
        $linked = $mode === null ? $wasLinked : $mode === 'exchange';
        if (!$linked) return ['fx_rate'=>null, 'fx_cost'=>null];
        if ($wasLinked && $cost === (int)$model->cost) return [];
        $current = self::status();
        Store::check($current['available'] && $quote === $current['rate'],
            'نرخ تتر تغییر کرده یا در دسترس نیست. نرخ را دوباره دریافت کنید.');
        return ['fx_rate'=>$quote, 'fx_cost'=>$cost];
    }

    private static function market()
    {
        return DB::table('store_exchange_rates')->where('asset', 'usdt');
    }

    public static function status(): array
    {
        $row = self::market()->first();
        return [
            'rate'=>$row->rate ? (int)$row->rate : null,
            'updated_at'=>$row->accepted_at ? date(DATE_ATOM, $row->accepted_at) : null,
            'pending'=>(bool)$row->candidate,
            'available'=>!$row->candidate && $row->rate && $row->accepted_at >= now()->timestamp - 600,
        ];
    }

    public static function refresh(): array
    {
        $now = now()->timestamp;
        if (!self::market()->where('attempted_at', '<=', $now-60)->update(['attempted_at'=>$now])) {
            return self::status();
        }
        try {
            $value = app(CryptoRateService::class)->tomanRate('usdt');
            if (!is_finite($value) || $value < 1 || $value > 2000000000) {
                throw new \RuntimeException('Invalid USDT rate');
            }
            $rate = (int)round($value);
        } catch (\Throwable $e) {
            Log::warning('store_rate_unavailable', ['error'=>$e->getMessage()]);
            return self::status();
        }
        DB::transaction(function () use ($rate, $now) {
            $row = self::market()->lockForUpdate()->first();
            if ($row->attempted_at != $now) return;
            if ($row->rate && abs($rate - $row->rate) * 10 > $row->rate &&
                (!$row->candidate || abs($rate - $row->candidate) * 100 > $row->candidate)) {
                self::market()->update(['candidate'=>$rate]);
                return;
            }
            self::market()->update(['rate'=>$rate, 'candidate'=>null, 'accepted_at'=>$now]);
        }, 3);
        return self::status();
    }

    public static function tick(): void
    {
        $linked = DB::table('store_models as m')->join('store_products as p','p.id','=','m.product_id')
            ->whereNull('p.deleted_at')->whereNotNull('m.fx_rate');
        if (!$linked->exists()) return;
        $quote = self::refresh();
        if (!$quote['available']) return;
        $linked->select('m.id')->chunkById(100, function ($models) use ($quote) {
            foreach ($models as $item) {
                try {
                    DB::transaction(function () use ($item, $quote) {
                        $model = DB::table('store_models')->lockForUpdate()->find($item->id);
                        if (!$model || !$model->fx_rate) return;
                        $cost = self::scale($model->fx_cost, $model->fx_rate, $quote['rate']);
                        if ($cost === (int)$model->cost) return;
                        $product = DB::table('store_products')->whereNull('deleted_at')
                            ->lockForUpdate()->find($model->product_id);
                        if (!$product || self::market()->value('rate') != $quote['rate']) return;
                        self::applyCost($model, $cost);
                        DB::table('store_products')->where('id',$product->id)->increment('revision', 1, ['updated_at'=>now()]);
                    }, 3);
                } catch (ValidationException $e) {
                    Log::warning('store_price_skipped', ['model'=>$item->id,'error'=>$e->getMessage()]);
                }
            }
        }, 'm.id', 'id');
    }
}
