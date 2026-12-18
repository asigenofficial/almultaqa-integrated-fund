<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class FundRecords
{
    public function __construct(private SharedAccess $access, private SharedChangeLog $audit) {}

    public function definition(string $resource): array
    {
        $d = config('management.'.$resource);
        abort_unless(is_array($d), 404);

        return $d;
    }

    public function query(string $resource, User $actor): Builder
    {
        $d = $this->definition($resource);
        $this->access->global($actor);
        if ($d['table'] === 'fund_showcase_items' && (! Schema::hasTable('fund_showcase_items') || ! Schema::hasTable('fund_showcase_media'))) {
            app(FinanceSchema::class)->install();
        }
        $q = DB::table($d['table']);
        if (isset($d['scope'])) {
            $q->where('scope', $d['scope']);
        }

        return $q;
    }

    public function find(string $resource, int $id, User $actor, bool $lock = false): object
    {
        $q = $this->query($resource, $actor)->where('id', $id);
        if ($lock) {
            $q->lockForUpdate();
        }
        $row = $q->first();
        abort_unless($row, 404);

        return $row;
    }

    public function save(string $resource, array $data, User $actor, ?int $id = null): object
    {
        return DB::transaction(function () use ($resource, $data, $actor, $id): object {
            $d = $this->definition($resource);
            $this->access->global($actor);
            $existing = $id ? $this->find($resource, $id, $actor, true) : null;
            foreach ($data as $key => $value) {
                if (is_string($value)) {
                    $data[$key] = strip_tags($value);
                }
            }
            $media = $data['media'] ?? null;
            unset($data['media']);
            if ($resource === 'fund-news') {
                $data['scope'] = 'fund';
                $data['branch_id'] = null;
                if (! empty($data['published_at'])) {
                    $data['published_at'] = Carbon::parse($data['published_at'], 'Asia/Riyadh')->utc()->format('Y-m-d H:i:s');
                }
            }
            if (in_array($resource, ['achievements', 'library'], true)) {
                $data['scope'] = $d['scope'];
            }
            if ($id) {
                DB::table($d['table'])->where('id', $id)->update($data);
            } else {
                $data['created_at'] = now('UTC')->format('Y-m-d H:i:s');
                if ($resource === 'fund-news') {
                    $data['slug'] = 'fund-'.Str::uuid();
                    $data['created_by_user_id'] = $actor->id;
                    $data['created_by_name'] = $actor->name;
                    $data['published_at'] = $data['published_at'] ?? $data['created_at'];
                }
                $id = DB::table($d['table'])->insertGetId($data);
            }
            if ($media !== null && in_array($resource, ['fund-news', 'achievements', 'library'], true)) {
                $this->access->require($actor, $resource === 'fund-news' ? 'news.media_upload' : 'cms.manage');
                $mediaTable = $resource === 'fund-news' ? 'news_media' : 'fund_showcase_media';
                $foreignKey = $resource === 'fund-news' ? 'news_id' : 'showcase_item_id';
                DB::table($mediaTable)->where($foreignKey, $id)->delete();
                foreach ($media as $i => $item) {
                    DB::table($mediaTable)->insert([$foreignKey => $id, 'url' => $item['url'], 'media_type' => $item['media_type'], 'caption_ar' => strip_tags($item['caption_ar'] ?? ''), 'sort_order' => $i, 'created_at' => now('UTC')->format('Y-m-d H:i:s')]);
                }
            }
            $this->audit->record($actor, $existing ? 'updated' : 'created', $resource, $id);

            return $this->find($resource, $id, $actor);
        }, 3);
    }

    public function archive(string $resource, int $id, User $actor): void
    {
        DB::transaction(function () use ($resource, $id, $actor): void {
            $d = $this->definition($resource);
            $this->find($resource, $id, $actor, true);
            DB::table($d['table'])->where('id', $id)->update(['status' => 'archived']);
            $this->audit->record($actor, 'archived', $resource, $id);
        });
    }
}
