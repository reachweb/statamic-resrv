<?php

namespace Reach\StatamicResrv\Tests\Extra;

use Reach\StatamicResrv\Models\Entry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\ExtraCategory;
use Reach\StatamicResrv\Models\ExtraCondition;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Tests\TestCase;

class ExtraCpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAdmin();
    }

    public function test_can_index_extras()
    {
        $extra = Extra::factory()->create();

        $response = $this->get(cp_route('resrv.extra.index'));
        $response->assertStatus(200)->assertSee($extra->slug);
    }

    public function test_can_index_a_statamic_entry_extras()
    {
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $extra = Extra::factory()->create();
        $entry = Entry::whereItemId($item->id());

        $entry->extras()->attach($extra);

        $response = $this->get(cp_route('resrv.extra.entryindex', $item->id()));
        $response->assertStatus(200)->assertSee($extra->slug);
    }

    public function test_can_add_extra()
    {
        $payload = [
            'name' => 'This is an extra',
            'slug' => 'this-is-an-extra',
            'price' => 150,
            'price_type' => 'perday',
            'allow_multiple' => 1,
            'maximum' => 3,
            'published' => 1,
        ];
        $response = $this->post(cp_route('resrv.extra.create'), $payload);
        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_extras', [
            'slug' => 'this-is-an-extra',
        ]);
    }

    public function test_can_add_extra_with_a_category()
    {
        ExtraCategory::factory()->create();
        $extra = Extra::factory()->withCategory()->make();

        $response = $this->post(cp_route('resrv.extra.create'), $extra->toArray());
        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_extras', [
            'slug' => $extra->slug,
            'category_id' => $extra->category_id,
        ]);
    }

    public function test_can_move_extra_between_categories()
    {
        ExtraCategory::factory()->create();
        ExtraCategory::factory()->create([
            'name' => 'Another category',
            'slug' => 'another-category',
        ]);
        $extra = Extra::factory()->withCategory()->create();

        $response = $this->patch(cp_route('resrv.extra.move', $extra->id), [
            'category_id' => 2,
            'order' => 1,
        ]);
        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_extras', [
            'slug' => $extra->slug,
            'category_id' => 2,
            'order' => 1,
        ]);
    }

    public function test_can_add_custom_extra()
    {
        $payload = [
            'name' => 'This is an extra',
            'slug' => 'this-is-an-extra',
            'price' => 150,
            'price_type' => 'custom',
            'custom' => 'adults',
            'override_label' => 'per person',
            'allow_multiple' => 1,
            'maximum' => 3,
            'published' => 1,
        ];
        $response = $this->post(cp_route('resrv.extra.create'), $payload);
        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_extras', [
            'slug' => 'this-is-an-extra',
            'custom' => 'adults',
            'override_label' => 'per person',
        ]);
    }

    public function test_can_update_extra()
    {
        $payload = [
            'name' => 'This is an extra',
            'slug' => 'this-is-an-extra',
            'price' => 150,
            'price_type' => 'perday',
            'allow_multiple' => 1,
            'maximum' => 3,
            'published' => 1,
        ];
        $response = $this->post(cp_route('resrv.extra.create'), $payload);
        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_extras', [
            'slug' => 'this-is-an-extra',
        ]);

        $payload2 = [
            'id' => 1,
            'name' => 'This is another extra',
            'slug' => 'something-else',
            'price' => 200,
            'price_type' => 'fixed',
            'allow_multiple' => 0,
            'order' => 1,
            'published' => 1,
        ];
        $response = $this->patch(cp_route('resrv.extra.update'), $payload2);
        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_extras', [
            'slug' => 'something-else',
        ]);
        $this->assertDatabaseMissing('resrv_extras', [
            'slug' => 'this-is-an-extra',
        ]);
    }

    public function test_can_delete_extra()
    {
        $extra = Extra::factory()->create();
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $entry = Entry::whereItemId($item->id());

        $entry->extras()->attach($extra);

        $this->delete(cp_route('resrv.extra.delete'), ['id' => $extra->id]);

        $this->assertFalse($entry->extras()->exists());
        $this->assertSoftDeleted($extra);

        // The relationship check above passes even with orphaned rows (the join filters
        // soft-deleted extras), so assert directly that the pivot row is gone.
        $this->assertDatabaseMissing('resrv_entry_extra', [
            'extra_id' => $extra->id,
        ]);
    }

    public function test_can_add_extra_to_statamic_entry()
    {
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $extra = Extra::factory()->create();
        $entry = Entry::whereItemId($item->id());

        $response = $this->post(cp_route('resrv.extra.add', $item->id()), [
            'id' => $extra->id,
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_entry_extra', [
            'entry_id' => $entry->id,
            'extra_id' => $extra->id,
        ]);
    }

    public function test_can_add_and_remove_extra_to_multiple_entries()
    {
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $item2 = $this->makeStatamicItemWithResrvAvailabilityField();
        $item3 = $this->makeStatamicItemWithResrvAvailabilityField();
        $entry = Entry::whereItemId($item->id());
        $entry2 = Entry::whereItemId($item2->id());
        $entry3 = Entry::whereItemId($item3->id());
        $extra = Extra::factory()->create();

        $payload = [
            'entries' => [
                $entry->id,
                $entry2->id,
                $entry3->id,
            ],
        ];

        $response = $this->post(cp_route('resrv.extra.massadd', $extra->id), $payload);

        $response->assertStatus(200);

        $this->assertDatabaseHas('resrv_entry_extra', [
            'entry_id' => $entry->id,
            'entry_id' => $entry2->id,
            'entry_id' => $entry3->id,
        ]);

        // Remove one entry
        $payload = [
            'entries' => [
                $entry2->id,
                $entry3->id,
            ],
        ];

        $response = $this->post(cp_route('resrv.extra.massadd', $extra->id), $payload);

        $this->assertDatabaseHas('resrv_entry_extra', [
            'entry_id' => $entry2->id,
            'entry_id' => $entry3->id,
        ]);
        $this->assertDatabaseMissing('resrv_entry_extra', [
            'entry_id' => $entry->id,
        ]);
    }

    public function test_can_get_all_entries_for_extra()
    {
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $item2 = $this->makeStatamicItemWithResrvAvailabilityField();
        $entry = Entry::whereItemId($item->id());
        $entry2 = Entry::whereItemId($item2->id());
        $extra = Extra::factory()->create();

        $extra->entries()->sync([
            $entry->id,
            $entry2->id,
        ]);

        $response = $this->get(cp_route('resrv.extra.entries', $extra->id));
        $response->assertStatus(200)->assertSee($entry->title)->assertSee($entry2->title);
    }

    public function test_can_remove_extra_from_statamic_entry()
    {
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $extra = Extra::factory()->create();
        $entry = Entry::whereItemId($item->id());

        $entry->extras()->attach($extra);

        $response = $this->post(cp_route('resrv.extra.remove', $item->id()), [
            'id' => $extra->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseMissing('resrv_entry_extra', [
            'entry_id' => $entry->id,
            'extra_id' => $extra->id,
        ]);
    }

    public function test_can_reorder_extras()
    {
        $extra = Extra::factory()->create();
        $extra2 = Extra::factory()->create(['id' => 2, 'order' => 2]);
        $extra3 = Extra::factory()->create(['id' => 3, 'order' => 3]);

        $response = $this->patch(cp_route('resrv.extra.order', $extra->id), [
            'order' => 3,
        ]);
        $response->assertStatus(200);
        $this->assertDatabaseHas('resrv_extras', [
            'id' => $extra['id'],
            'order' => 3,
        ]);
        $this->assertDatabaseHas('resrv_extras', [
            'id' => $extra2['id'],
            'order' => 1,
        ]);
        $this->assertDatabaseHas('resrv_extras', [
            'id' => $extra3['id'],
            'order' => 2,
        ]);
    }

    public function test_reordering_extras_is_scoped_to_their_category()
    {
        [$categoryA, $categoryB] = ExtraCategory::factory()->count(2)->create();

        // Numbered across both categories, as extras once were. The factory fixes the id, so set it.
        foreach ([[1, $categoryA], [2, $categoryA], [3, $categoryB], [4, $categoryB]] as [$id, $category]) {
            Extra::factory()->create(['id' => $id, 'category_id' => $category->id, 'order' => $id]);
        }

        // Extras.vue sends the 1-based position within the category's own list.
        $this->patch(cp_route('resrv.extra.order', 3), ['order' => 2])->assertStatus(200);

        $this->assertEquals([4, 3], Extra::where('category_id', $categoryB->id)->pluck('id')->all());
        $this->assertEquals([1, 2], Extra::where('category_id', $categoryA->id)->pluck('id')->all());
    }

    public function test_can_index_extras_and_conditions()
    {
        $extra = Extra::factory()->create();
        $condition = ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra->id,
        ]);

        $response = $this->get(cp_route('resrv.extra.index'));
        $response->assertStatus(200)->assertSee($extra->slug)->assertSee('extra_selected');
    }

    public function test_can_index_a_statamic_entry_extras_and_conditions()
    {
        $item = $this->makeStatamicItemWithResrvAvailabilityField();
        $extra = Extra::factory()->create();
        $condition = ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra->id,
        ]);

        $payload = [
            'id' => $extra->id,
        ];

        $this->post(cp_route('resrv.extra.add', $item->id()), $payload);

        $response = $this->get(cp_route('resrv.extra.entryindex', $item->id()));
        $response->assertStatus(200)->assertSee($extra->slug)->assertSee('extra_selected');
    }

    public function test_can_create_a_condition()
    {
        $extra = Extra::factory()->create();

        $payload = [
            'conditions' => [
                [
                    'operation' => 'required',
                    'type' => 'pickup_time',
                    'time_start' => '21:00',
                    'time_end' => '08:00',
                ],
            ],
        ];

        $response = $this->post(cp_route('resrv.extra.conditions', $extra->id), $payload);
        $this->assertDatabaseHasJsonColumn('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ], 'conditions', [
            [
                'operation' => 'required',
                'type' => 'pickup_time',
                'time_start' => '21:00',
                'time_end' => '08:00',
            ],
        ]);
        $response->assertStatus(200);
    }

    public function test_can_create_a_rate_condition_and_refuses_unknown_or_missing_rates()
    {
        $extra = Extra::factory()->create();
        $rates = Rate::factory()->count(2)->sequence(['slug' => 'full-day'], ['slug' => 'sunset'])->create();
        $post = fn ($value) => $this->postJson(cp_route('resrv.extra.conditions', $extra->id), [
            'conditions' => [['operation' => 'show', 'type' => 'rate', 'value' => $value]],
        ]);

        $post($rates->pluck('id')->all())->assertStatus(200);
        $this->assertSame(
            [['operation' => 'show', 'type' => 'rate', 'value' => $rates->pluck('id')->all()]],
            ExtraCondition::find($extra->id)->conditions->all(),
        );

        $this->withExceptionHandling();
        foreach ([[], [$rates->first()->id, 999], 'full-day', null] as $invalid) {
            $post($invalid)->assertStatus(422)->assertJsonValidationErrors('conditions.0.value');
        }
    }

    public function test_can_create_multiple_conditions()
    {
        $extra = Extra::factory()->create();

        $payload = [
            'conditions' => [
                [
                    'operation' => 'required',
                    'type' => 'pickup_time',
                    'time_start' => '21:00',
                    'time_end' => '08:00',
                ],
                [
                    'operation' => 'show',
                    'type' => 'extra_selected',
                    'comparison' => '==',
                    'value' => '2',
                ],
            ],
        ];

        $response = $this->post(cp_route('resrv.extra.conditions', $extra->id), $payload);
        $this->assertDatabaseHasJsonColumn('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ], 'conditions', [
            [
                'operation' => 'required',
                'type' => 'pickup_time',
                'time_start' => '21:00',
                'time_end' => '08:00',
            ],
            [
                'operation' => 'show',
                'type' => 'extra_selected',
                'comparison' => '==',
                'value' => '2',
            ],
        ]);
        $response->assertStatus(200);
    }

    public function test_can_edit_a_condition()
    {
        $extra = Extra::factory()->create();
        ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra->id,
        ]);

        $payload = [
            'conditions' => [
                [
                    'operation' => 'hide',
                    'type' => 'extra_selected',
                    'comparison' => '!=',
                    'value' => '4',
                ],
            ],
        ];

        $response = $this->post(cp_route('resrv.extra.conditions', $extra->id), $payload);
        $this->assertDatabaseHasJsonColumn('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ], 'conditions', [
            [
                'operation' => 'hide',
                'type' => 'extra_selected',
                'comparison' => '!=',
                'value' => '4',
            ],
        ]);
        // The assertDatabaseHasJsonColumn above confirms the new value,
        // which means the old value has been replaced
        $response->assertStatus(200);
    }

    public function test_can_edit_multiple_conditions()
    {
        $extra = Extra::factory()->create();

        $payload = [
            'conditions' => [
                [
                    'operation' => 'required',
                    'type' => 'pickup_time',
                    'time_start' => '21:00',
                    'time_end' => '08:00',
                ],
                [
                    'operation' => 'show',
                    'type' => 'extra_selected',
                    'comparison' => '==',
                    'value' => '2',
                ],
            ],
        ];

        $this->post(cp_route('resrv.extra.conditions', $extra->id), $payload);

        $payload = [
            'conditions' => [
                [
                    'operation' => 'require',
                    'type' => 'reservation_dates',
                    'date_start' => today()->toIso8601String(),
                    'date_end' => today()->add(10, 'day')->toIso8601String(),
                ],
                [
                    'operation' => 'show',
                    'type' => 'extra_selected',
                    'comparison' => '==',
                    'value' => '2',
                ],
            ],
        ];
        $response = $this->post(cp_route('resrv.extra.conditions', $extra->id), $payload);
        $this->assertDatabaseHasJsonColumn('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ], 'conditions', [
            [
                'operation' => 'require',
                'type' => 'reservation_dates',
                'date_start' => today()->toIso8601String(),
                'date_end' => today()->add(10, 'day')->toIso8601String(),
            ],
            [
                'operation' => 'show',
                'type' => 'extra_selected',
                'comparison' => '==',
                'value' => '2',
            ],
        ]);
        $response->assertStatus(200);
    }

    public function test_can_remove_conditions_if_empty()
    {
        $extra = Extra::factory()->create();
        $condition = ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra->id,
        ]);

        $payload = [
            'conditions' => [],
        ];

        $response = $this->post(cp_route('resrv.extra.conditions', $extra->id), $payload);
        $this->assertDatabaseMissing('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ]);
        $response->assertStatus(200);
    }

    public function test_deleting_extra_removes_conditions()
    {
        $extra = Extra::factory()->create();
        $condition = ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra->id,
        ]);

        $payload = [
            'id' => $extra->id,
        ];

        $response = $this->delete(cp_route('resrv.extra.delete'), $payload);
        $response->assertStatus(200);
        $this->assertDatabaseMissing('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ]);
    }

    public function test_updating_a_non_existent_extra_returns_404()
    {
        $this->withExceptionHandling();

        $payload = [
            'id' => 99999,
            'name' => 'This is an extra',
            'slug' => 'this-is-an-extra',
            'price' => 150,
            'price_type' => 'perday',
            'allow_multiple' => 0,
            'order' => 1,
            'published' => 1,
        ];

        $response = $this->patch(cp_route('resrv.extra.update'), $payload);
        $response->assertNotFound();
    }

    public function test_setting_conditions_on_a_non_existent_extra_returns_404()
    {
        $this->withExceptionHandling();

        $payload = [
            'conditions' => [],
        ];

        $response = $this->post(cp_route('resrv.extra.conditions', 99999), $payload);
        $response->assertNotFound();
    }

    public function test_can_remove_conditions_when_key_is_omitted()
    {
        $extra = Extra::factory()->create();
        ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra->id,
        ]);

        $response = $this->post(cp_route('resrv.extra.conditions', $extra->id), []);
        $response->assertStatus(200);
        $this->assertDatabaseMissing('resrv_extra_conditions', [
            'extra_id' => $extra->id,
        ]);
    }
}
