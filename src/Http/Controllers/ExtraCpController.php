<?php

namespace Reach\StatamicResrv\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Reach\StatamicResrv\Models\Entry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\Rate;

class ExtraCpController extends Controller
{
    protected $extra;

    public function __construct(Extra $extra)
    {
        $this->extra = $extra;
    }

    public function indexCp()
    {
        return Inertia::render('resrv::Extras/Index');
    }

    public function index()
    {
        return response()->json($this->extra->with('category')->get());
    }

    public function entryIndex($statamic_id)
    {
        $entry = Entry::whereItemId($statamic_id);
        $extras = $this->extra->with('entries')->get();

        $extras->each(function ($extra) use ($entry) {
            $extra->setAttribute('enabled', $extra->entries->contains($entry));
        });

        return response()->json($extras);
    }

    public function create(Request $request)
    {
        $data = $request->validate([
            'name' => 'required',
            'slug' => 'required',
            'category_id' => 'nullable|integer|exists:resrv_extra_categories,id',
            'description' => 'sometimes',
            'price' => 'required|numeric',
            'price_type' => 'required',
            'custom' => 'required_if:price_type,custom',
            'override_label' => 'string|nullable',
            'allow_multiple' => 'required|boolean',
            'maximum' => 'required_if:allow_multiple,true|integer|nullable',
            'published' => 'required|boolean',
        ]);
        $order = $this->extra->max('order') + 1;
        $data['order'] = $order;

        $extra = $this->extra->create($data);

        return response()->json(['id' => $extra->id]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'name' => 'required',
            'slug' => 'required',
            'category_id' => 'nullable|integer|exists:resrv_extra_categories,id',
            'description' => 'sometimes',
            'price' => 'required|numeric',
            'price_type' => 'required',
            'custom' => 'required_if:price_type,custom',
            'override_label' => 'string|nullable',
            'allow_multiple' => 'required|boolean',
            'maximum' => 'required_if:allow_multiple,true|integer|nullable',
            'order' => 'required|integer',
            'published' => 'required|boolean',
        ]);

        $extra = $this->extra->findOrFail($data['id'])->update($data);

        return response()->json(['id' => $data['id']]);
    }

    public function updateCategories(Request $request)
    {
        $data = $request->validate([
            '*.id' => 'required|integer',
            '*.category_id' => 'nullable|integer|exists:resrv_extra_categories,id',
            '*.order' => 'required|integer',
        ]);

        foreach ($data as $item) {
            $extra = $this->extra->findOrFail($item['id']);
            $extra->update([
                'category_id' => $item['category_id'],
                'order' => $item['order'],
            ]);
        }

        return response()->json(['success' => true]);
    }

    public function associate(Request $request, $statamic_id)
    {
        $data = $request->validate([
            'id' => 'required|integer',
        ]);

        $entry = Entry::whereItemId($statamic_id);
        $entry->extras()->attach($data['id']);

        return response(200);
    }

    public function disassociate(Request $request, $statamic_id)
    {
        $data = $request->validate([
            'id' => 'required|integer',
        ]);

        $entry = Entry::whereItemId($statamic_id);
        $entry->extras()->detach($data['id']);

        return response(200);
    }

    public function massAssociate(Request $request, $extra_id)
    {
        $data = $request->validate([
            'entries' => 'sometimes|array',
        ]);

        $extra = $this->extra->findOrFail($extra_id);
        $extra->entries()->sync($data['entries'] ?? []);

        return response(200);
    }

    public function conditions(Request $request, $extra_id)
    {
        $data = $request->validate([
            'conditions' => 'sometimes|array',
            'conditions.*' => 'array:operation,type,comparison,value,date_start,date_end,time_start,time_end',
            'conditions.*.operation' => 'required_with:conditions|string',
            'conditions.*.type' => 'required_with:conditions|string',
            'conditions.*.date_start' => 'required_if:conditions.*.type,reservation_dates',
            'conditions.*.date_end' => 'required_if:conditions.*.type,reservation_dates',
            'conditions.*.time_start' => 'required_if:conditions.*.type,pickup_time|required_if:conditions.*.type,dropoff_time',
            'conditions.*.time_end' => 'required_if:conditions.*.type,pickup_time|required_if:conditions.*.type,dropoff_time',
            'conditions.*.value' => 'required_if:conditions.*.type,extra_selected|required_if:conditions.*.type,extra_not_selected|required_if:conditions.*.type,reservation_duration|required_if:conditions.*.type,extra_in_category_selected|required_if:conditions.*.type,no_extra_in_category_selected|required_if:conditions.*.type,rate',
            'conditions.*.comparison' => 'required_if:conditions.*.type,reservation_duration',
        ]);

        // A rate condition holds the ids of the rates it names.
        $rateErrors = collect($data['conditions'] ?? [])
            ->filter(fn (array $condition) => $condition['type'] === 'rate')
            ->reject(function (array $condition) {
                $ids = $condition['value'] ?? null;

                return is_array($ids) && $ids !== [] && array_is_list($ids)
                    && collect($ids)->every(fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)))
                    && Rate::whereIn('id', $ids)->count() === count(array_unique(array_map('intval', $ids)));
            })
            ->mapWithKeys(fn ($condition, $index) => ["conditions.{$index}.value" => __('Choose one or more rates.')]);

        if ($rateErrors->isNotEmpty()) {
            throw ValidationException::withMessages($rateErrors->all());
        }

        $extra = $this->extra->findOrFail($extra_id);

        if (! empty($data['conditions'])) {
            $extra->conditions()
                ->updateOrCreate(
                    ['extra_id' => $extra_id],
                    $data
                );
        } else {
            $extra->conditions()->delete();
        }

        return response(200);
    }

    public function move(Request $request, Extra $extra)
    {
        $data = $request->validate([
            'category_id' => 'nullable|integer|exists:resrv_extra_categories,id',
            'order' => 'required|integer',
        ]);

        $extra->category_id = $data['category_id'];
        $extra->save();

        $extra->changeOrder($data['order']);

        return response(200);
    }

    public function order(Request $request, Extra $extra)
    {
        $data = $request->validate([
            'order' => 'required|integer',
        ]);

        $extra->changeOrder($data['order']);

        return response(200);
    }

    public function delete(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
        ]);
        $extra = $this->extra->destroy($data['id']);

        DB::table('resrv_extra_conditions')
            ->where('extra_id', $data['id'])
            ->delete();

        DB::table('resrv_dynamic_pricing_assignments')
            ->where('dynamic_pricing_assignment_type', 'Reach\StatamicResrv\Models\Extra')
            ->where('dynamic_pricing_assignment_id', $data['id'])
            ->delete();

        // The Extra is soft-deleted, so the cascadeOnDelete() FK never fires — remove the
        // entry pivot rows explicitly to avoid leaving them orphaned behind a trashed extra.
        DB::table('resrv_entry_extra')
            ->where('extra_id', $data['id'])
            ->delete();

        return response(200);
    }

    public function entries(Extra $extra)
    {
        return response()->json($extra->entries);
    }
}
