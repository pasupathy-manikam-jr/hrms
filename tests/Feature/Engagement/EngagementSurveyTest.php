<?php

namespace Tests\Feature\Engagement;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Engagement\EngagementAnswer;
use App\Models\Engagement\EngagementCampaign;
use App\Models\Engagement\EngagementElement;
use App\Models\Engagement\EngagementResponse;
use App\Models\Engagement\EngagementStatement;
use App\Models\User;
use App\Support\Engagement\EngagementReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class EngagementSurveyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_migration_seeds_the_default_bank_and_tiers()
    {
        $this->assertSame(8, EngagementElement::count());
        $this->assertSame(67, EngagementStatement::count());
        $this->assertSame(8, EngagementStatement::where('reverse_scored', true)->count());
        $this->assertDatabaseCount('engagement_tiers', 5);
    }

    public function test_statements_can_be_listed_created_toggled_and_deleted_only_while_unused()
    {
        $this->actingAs($this->userWithRole());
        $element = EngagementElement::firstOrFail();

        $this->get(route('engagement.statements.index', ['element' => $element->id]))
            ->assertInertia(fn ($page) => $page->component('engagement/statements/index')->has('statements.data', 8)->has('tiers', 5));

        $this->post(route('engagement.statements.store'), ['text' => ''])->assertSessionHasErrors('text');
        $this->post(route('engagement.statements.store'), ['text' => 'I like Mondays', 'engagement_element_id' => $element->id, 'reverse_scored' => true])
            ->assertSessionHasNoErrors();
        $statement = EngagementStatement::where('text', 'I like Mondays')->firstOrFail();
        $this->assertTrue($statement->reverse_scored);

        $this->put(route('engagement.statements.toggle-status', $statement));
        $this->assertFalse($statement->fresh()->is_active);

        // A statement a campaign asks can't be deleted.
        $used = EngagementStatement::where('is_active', true)->firstOrFail();
        $this->post(route('engagement.campaigns.store'), ['name' => 'Q1', 'status' => 'draft', 'min_group_size' => 5, 'statement_ids' => [$used->id]]);
        $this->delete(route('engagement.statements.destroy', $used));
        $this->assertModelExists($used);

        $this->delete(route('engagement.statements.destroy', $statement));
        $this->assertModelMissing($statement);
    }

    public function test_a_campaign_asks_the_picked_statements_in_bank_order_and_locks_them_once_answered()
    {
        $this->actingAs($this->userWithRole());
        $inactive = EngagementStatement::query()->inBankOrder()->first();
        $inactive->update(['is_active' => false]);
        $active = EngagementStatement::query()->inBankOrder()->where('is_active', true)->limit(3)->pluck('engagement_statements.id');
        [$first, $second, $third] = $active->all();

        $this->get(route('engagement.campaigns.index'))
            ->assertInertia(fn ($page) => $page->component('engagement/campaigns/index')->has('statements', 67));

        $this->post(route('engagement.campaigns.store'), ['name' => '', 'status' => 'bogus', 'min_group_size' => 1, 'statement_ids' => []])
            ->assertSessionHasErrors(['name', 'status', 'min_group_size', 'statement_ids']);
        $this->post(route('engagement.campaigns.store'), ['name' => 'Pulse', 'status' => 'draft', 'min_group_size' => 5, 'statement_ids' => [$inactive->id]])
            ->assertSessionHasErrors('statement_ids.0');

        // Picked out of order: asked in bank order.
        $this->post(route('engagement.campaigns.store'), ['name' => 'Pulse', 'status' => 'draft', 'min_group_size' => 5, 'statement_ids' => [$third, $first]])
            ->assertSessionHasNoErrors();
        $campaign = EngagementCampaign::where('name', 'Pulse')->firstOrFail();
        $this->assertSame([$first, $third], $campaign->statements()->orderByPivot('sort_order')->pluck('engagement_statements.id')->all());

        $this->put(route('engagement.campaigns.update', $campaign), ['name' => 'Pulse', 'status' => 'open', 'min_group_size' => 6, 'statement_ids' => [$first, $second, $third]])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $campaign->statements()->count());
        $this->assertSame('open', $campaign->fresh()->status);

        $this->get(route('engagement.campaigns.index'))
            ->assertInertia(fn ($page) => $page->where('campaigns.data.0.statements_count', 3)->where('campaigns.data.0.statements', fn ($statements) => collect($statements)->pluck('id')->sort()->values()->all() === $active->sort()->values()->all()));

        // Once someone has answered, the questions are fixed but the rest can still change.
        $this->respond($campaign, Employee::factory()->create(), 3);
        $this->put(route('engagement.campaigns.update', $campaign), ['name' => 'Pulse', 'status' => 'open', 'min_group_size' => 6, 'statement_ids' => [$first]])
            ->assertSessionHasErrors('statement_ids');
        $this->put(route('engagement.campaigns.update', $campaign), ['name' => 'Pulse', 'status' => 'closed', 'min_group_size' => 6, 'statement_ids' => [$third, $second, $first]])
            ->assertSessionHasNoErrors();
        $this->assertSame('closed', $campaign->fresh()->status);
        $this->assertSame(3, $campaign->statements()->count());
    }

    public function test_an_employee_answers_an_open_campaign_once()
    {
        $campaign = $this->openCampaign();
        $user = $this->employeeUser();

        $this->actingAs($user)->get(route('engagement.my.index'))
            ->assertInertia(fn ($page) => $page->component('engagement/my/index')->where('campaigns.0.can_answer', true));
        $this->get(route('engagement.my.show', $campaign))
            ->assertInertia(fn ($page) => $page->component('engagement/my/show')->has('statements', 67)->has('ratings', 4));

        // Every statement must be answered on the 1-4 scale.
        $ids = $campaign->statements()->pluck('engagement_statements.id');
        $partial = $ids->take(66)->mapWithKeys(fn ($id) => [$id => 3])->all();
        $this->post(route('engagement.my.store', $campaign), ['answers' => [...$partial, $ids->last() => 9]])
            ->assertSessionHasErrors("answers.{$ids->last()}");
        $this->assertDatabaseCount('engagement_responses', 0);

        $this->post(route('engagement.my.store', $campaign), ['answers' => $ids->mapWithKeys(fn ($id) => [$id => 4])->all()])
            ->assertRedirect(route('engagement.my.index'));

        $response = EngagementResponse::sole();
        $this->assertSame($user->employee->department_id, $response->department_id);
        $this->assertSame(67, $response->answers()->count());

        $this->post(route('engagement.my.store', $campaign), ['answers' => $ids->mapWithKeys(fn ($id) => [$id => 1])->all()]);
        $this->assertSame(1, EngagementResponse::count());
    }

    public function test_closed_campaigns_and_non_employees_cannot_be_answered()
    {
        $campaign = $this->openCampaign();
        $campaign->update(['status' => 'closed']);
        $ids = $campaign->statements()->pluck('engagement_statements.id');

        $this->actingAs($this->employeeUser())
            ->post(route('engagement.my.store', $campaign), ['answers' => $ids->mapWithKeys(fn ($id) => [$id => 4])->all()]);
        $this->assertDatabaseCount('engagement_responses', 0);

        $campaign->update(['status' => 'open']);
        $this->actingAs($this->userWithRole('hr'))->get(route('engagement.my.show', $campaign))->assertForbidden();
    }

    public function test_results_score_favourable_answers_with_reverse_scoring_and_hide_small_groups()
    {
        $campaign = $this->openCampaign();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $support = Department::factory()->create(['name' => 'Support']);

        // 5 in Sales agree with everything; 2 in Support disagree with everything.
        foreach ([[$sales, 4], [$sales, 4], [$sales, 4], [$sales, 4], [$sales, 4], [$support, 1], [$support, 1]] as [$department, $rating]) {
            $this->respond($campaign, Employee::factory()->create(['department_id' => $department->id]), $rating);
        }

        $this->actingAs($this->userWithRole())
            ->get(route('engagement.campaigns.show', [$campaign, 'by' => 'department']))
            ->assertInertia(fn ($page) => $page
                ->component('engagement/campaigns/show')
                ->where('summary.respondents', 7)
                ->where('summary.suppressed', false)
                // Agreeing with a reverse-scored statement is unfavourable: Sales scores 59/67 per person,
                // Support (disagreeing with everything) scores 8/67; overall = (5×59 + 2×8) / (7×67).
                ->where('summary.overall', round((5 * 59 + 2 * 8) / (7 * 67), 2))
                ->where('summary.tiers.0.count', 0)
                ->where('breakdown.rows', fn ($rows) => count($rows) === 1 && $rows[0]['label'] === 'Sales' && $rows[0]['respondents'] === 5)
                ->where('breakdown.hidden', 1)
                ->missing('summary.respondent_ids'));
    }

    public function test_results_stay_hidden_until_the_minimum_group_has_answered()
    {
        $campaign = $this->openCampaign();
        $this->respond($campaign, Employee::factory()->create(), 4);

        $this->actingAs($this->userWithRole())
            ->get(route('engagement.campaigns.show', $campaign))
            ->assertInertia(fn ($page) => $page
                ->where('summary.suppressed', true)
                ->where('summary.overall', null)
                ->where('breakdown', null));
    }

    public function test_a_client_survey_goes_out_as_an_excel_questionnaire_and_its_form_responses_import_back()
    {
        $this->actingAs($this->userWithRole());
        $leadership = EngagementElement::where('name', 'Leadership')->firstOrFail();
        [$first, $second] = $leadership->statements()->where('reverse_scored', false)->orderBy('sort_order')->limit(2)->get()->all();
        $overall = EngagementStatement::whereNull('engagement_element_id')->where('reverse_scored', false)->firstOrFail();
        $campaign = EngagementCampaign::create(['name' => 'Acme 2027', 'status' => 'closed', 'min_group_size' => 5, 'headcount' => 40]);
        $campaign->syncStatements([$overall->id, $second->id, $first->id]);

        $download = $this->get(route('engagement.campaigns.questionnaire', $campaign))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'q').'.xlsx';
        file_put_contents($path, $download->streamedContent());
        $book = IOFactory::load($path);
        $this->assertSame("Q2. {$second->text}", $book->getSheetByName('Responses')?->getCell('F1')->getValue());
        $this->assertSame($overall->text, $book->getSheetByName('Questionnaire')?->getCell('C8')->getValue());

        // A Google Forms export: Q-prefixed title, a grid row, plain title; labels or numbers; extra columns ignored.
        $csv = [['Timestamp', 'Department', 'Gender', 'Age', 'Years of service', "Q1. {$first->text}", "Leadership [{$second->text}]", $overall->text, 'Any comments?']];
        foreach (range(0, 11) as $i) {
            $rating = $i % 4 + 1;
            $csv[] = ['2026/12/01', $i < 6 ? 'Finance' : 'Ops', 'Female', '25 - 34', '4', EngagementAnswer::RATINGS[$rating], $rating, $rating, $i === 0 ? 'More training please' : ''];
        }
        $csv[] = ['2026/12/01', 'Ops', 'Male', '30', '1', 'Maybe', '', '3', ''];
        $csv[] = ['', '', '', '', '', '', '', '', ''];
        $file = fn () => UploadedFile::fake()->createWithContent('responses.csv', implode("\n", array_map(fn ($row) => implode(',', array_map(fn ($cell) => '"'.$cell.'"', $row)), $csv)));

        $this->post(route('engagement.campaigns.import', $campaign), ['file' => $file()])
            ->assertInertiaFlash('import', ['imported' => 12, 'skipped' => [['row' => 14, 'errors' => ['Q1 "Maybe" is not one of the answers.', 'Q2 is not answered.']]]]);
        $this->post(route('engagement.campaigns.import', $campaign), ['file' => $file()]);
        $this->assertSame(12, $campaign->responses()->count(), 'Importing again replaces the earlier import.');
        $this->assertDatabaseHas('engagement_responses', ['employee_id' => null, 'department_name' => 'Finance', 'gender' => 'female', 'age_band' => '25-34', 'tenure_band' => '3-5', 'comment' => 'More training please']);

        $this->post(route('engagement.campaigns.import', $campaign), ['file' => UploadedFile::fake()->createWithContent('x.csv', "Department\nOps")])
            ->assertSessionHasErrors('file');

        // Leadership ratings move exactly with the overall statement: impact 1, and its two statements agree (alpha 1).
        $this->get(route('engagement.campaigns.show', [$campaign, 'by' => 'department']))
            ->assertInertia(fn ($page) => $page
                ->where('summary.respondents', 12)
                ->where('summary.response_rate', 0.3)
                ->where('summary.elements.0.impact', 1)
                ->where('summary.elements.0.reliability', 1)
                ->where('summary.concerns.0.name', 'Leadership')
                ->where('summary.comments', ['More training please'])
                ->where('breakdown.rows', fn ($rows) => collect($rows)->pluck('label')->all() === ['Finance', 'Ops']));

        $this->get(route('engagement.campaigns.report', $campaign))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_correlation_and_cronbach_alpha()
    {
        $this->assertEqualsWithDelta(1.0, EngagementReport::correlation([1, 2, 3], [2, 4, 6]), 1e-9);
        $this->assertEqualsWithDelta(-1.0, EngagementReport::correlation([1, 2, 3], [3, 2, 1]), 1e-9);
        $this->assertNull(EngagementReport::correlation([1, 1, 1], [1, 2, 3]));
        $this->assertEqualsWithDelta(1.0, EngagementReport::cronbachAlpha([[1, 2, 3, 4], [1, 2, 3, 4]]), 1e-9);
        // Items that disagree completely cancel out: totals never vary.
        $this->assertNull(EngagementReport::cronbachAlpha([[1, 2, 3, 4], [4, 3, 2, 1]]));
        $this->assertNull(EngagementReport::cronbachAlpha([[1, 2, 3]]));
    }

    public function test_employees_cannot_manage_campaigns_or_see_results()
    {
        $campaign = $this->openCampaign();
        $this->actingAs($this->employeeUser());

        $this->get(route('engagement.campaigns.index'))->assertForbidden();
        $this->get(route('engagement.campaigns.show', $campaign))->assertForbidden();
        $this->get(route('engagement.statements.index'))->assertForbidden();
        $this->post(route('engagement.campaigns.store'), ['name' => 'X', 'status' => 'open', 'min_group_size' => 5])->assertForbidden();
        $this->delete(route('engagement.campaigns.destroy', $campaign))->assertForbidden();
        $this->post(route('engagement.campaigns.import', $campaign))->assertForbidden();
        $this->get(route('engagement.campaigns.report', $campaign))->assertForbidden();
        $this->assertModelExists($campaign);
    }

    private function openCampaign(): EngagementCampaign
    {
        $campaign = EngagementCampaign::create(['name' => 'Pulse', 'status' => 'open', 'min_group_size' => 5]);
        $campaign->syncStatements();

        return $campaign;
    }

    private function employeeUser(): User
    {
        $user = $this->userWithRole('employee');
        Employee::factory()->create(['user_id' => $user->id]);

        return $user->fresh();
    }

    private function respond(EngagementCampaign $campaign, Employee $employee, int $rating): void
    {
        $response = EngagementResponse::create([...EngagementResponse::snapshotOf($employee), 'engagement_campaign_id' => $campaign->id]);

        EngagementAnswer::insert($campaign->statements()->pluck('engagement_statements.id')->map(fn ($id) => [
            'engagement_response_id' => $response->id,
            'engagement_statement_id' => $id,
            'rating' => $rating,
        ])->all());
    }
}
