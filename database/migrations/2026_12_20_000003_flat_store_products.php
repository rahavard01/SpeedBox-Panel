<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('store_products','deleted_at')) {
            Schema::table('store_products', fn(Blueprint $t) => $t->softDeletes());
        }
        if (!Schema::hasColumn('store_products','revision')) {
            Schema::table('store_products', fn(Blueprint $t) => $t->unsignedInteger('revision')->default(1));
        }
        if (!Schema::hasTable('store_product_access')) {
            Schema::create('store_product_access', function (Blueprint $t) {
                $t->foreignId('product_id')->constrained('store_products');
                $t->unsignedBigInteger('partner_id');
                $t->primary(['product_id','partner_id']);
            });
        }
        // Keep each existing inventory key. Orders, encrypted units, open
        // payments and per-bot prices continue referencing the same row.
        DB::transaction(function () {
            $position = 0;
            foreach (DB::table('store_products')->orderBy('position')->orderBy('id')->get() as $product) {
                $rows = DB::table('store_models')->where('product_id',$product->id)->orderBy('id')->get();
                foreach ($rows as $i=>$row) {
                    $fields=(array)$product;
                    unset($fields['id']);
                    $label = trim($row->label);
                    $full = $product->title;
                    if ($label !== '' && $label !== $full && !str_ends_with($full,' '.$label)) $full .= ' '.$label;
                    $title=mb_substr($full,0,96);
                    for ($n=1; DB::table('store_products')->where('category',$product->category)->where('title',$title)
                        ->when(!$i,fn($q)=>$q->where('id','!=',$product->id))->exists(); $n++) {
                        $suffix=' ('.$row->id.'-'.$n.')';
                        $title=mb_substr($full,0,96-mb_strlen($suffix)).$suffix;
                    }
                    $fields['title']=$title;
                    $fields['kind']=$product->kind==='file'?'file':'text';
                    $fields['position']=++$position;
                    $fields['active']=$product->active && $row->active;
                    if ($i) $id=DB::table('store_products')->insertGetId($fields);
                    else {
                        $id=$product->id;
                        DB::table('store_products')->where('id',$id)->update($fields);
                    }
                    DB::table('store_models')->where('id',$row->id)->update(['product_id'=>$id,'label'=>'','active'=>true]);
                }
            }
            // Previously hidden catalogs must stay hidden until a product is enabled.
            DB::table('store_prices')->whereIn('setting_id', DB::table('store_channels')
                ->select('setting_id')->where('enabled',false))->update(['enabled'=>false]);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring grouped products requires the pre-migration database backup.');
    }
};
