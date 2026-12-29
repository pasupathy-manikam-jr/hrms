<?php

namespace App\Support\Statutory;

use App\Models\EmployeeTaxClaim;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * The reliefs an employee can claim from their monthly tax on Form TP1 (or already claimed with a previous employer
 * that year, Form TP3): ΣLP + LP1 in LHDN's formula, and zakat paid directly, which comes off the tax itself.
 *
 * Every limit is from LHDN's "Specification for MTD Calculations Using Computerised Calculation for 2027": section E
 * paragraph 14(ii) and Form TP1 (1/2027), Exhibit 1. `form` is the item number there. What differs in 2026 is from the
 * "Current Treatment" parts of its section C; an item it does not mention is the same in both years. `from` and `to`
 * are the first and last year the document allows an item.
 *
 * Not enforced, because only the employee's receipts show them: conditions on who and what qualifies, breastfeeding
 * equipment once every 2 years, and the once in 2 or 3 years rules within C14.
 */
class TaxReliefs
{
    /** The first year the document gives limits for. */
    public const FIRST_YEAR = 2026;

    /** Zakat paid directly to the zakat authority: no limit, off the tax and not off the income (E.15b, TP1 D1a). */
    public const ZAKAT = 'zakat';

    /** The yearly limit (RM) of each group of items. */
    public const GROUPS = [
        'parents' => ['label' => 'Parents and grandparents', 'limit' => 8000],
        'equipment' => ['label' => 'Disability equipment', 'limit' => 6000],
        'study' => ['label' => 'Study fees', 'limit' => 7000],
        'health' => ['label' => 'Health', 'limit' => 10000],
        // C.4: a relief of its own in 2026, part of the health limit from 2027.
        'breastfeeding' => ['label' => 'Breastfeeding equipment', 'limit' => 1000],
        'lifestyle' => ['label' => 'Lifestyle', 'limit' => 2500],
        'sports' => ['label' => 'Sports', 'limit' => 1000],
        'childcare' => ['label' => 'Child care', 'limit' => 3000],
        'sspn' => ['label' => 'Education savings (SSPN)', 'limit' => 8000],
        'alimony' => ['label' => 'Alimony', 'limit' => 4000],
        'insurance' => ['label' => 'Life insurance and voluntary EPF', 'limit' => 7000],
        'prs' => ['label' => 'Private retirement scheme', 'limit' => 3000],
        'medical_insurance' => ['label' => 'Education and medical insurance', 'limit' => 4000],
        // C.9: RM350 in 2026; RM500 from 2027, with the additional RM150.
        'socso' => ['label' => 'SOCSO', 'limit' => 500],
        'green' => ['label' => 'EV charging, composting, CCTV', 'limit' => 2500],
        'home_loan' => ['label' => 'First home loan interest', 'limit' => 7000],
        'tourism' => ['label' => 'Domestic tourism', 'limit' => 1000],
        self::ZAKAT => ['label' => 'Zakat', 'limit' => null],
    ];

    /** `limit` (RM a year) only where an item has its own within the group's. */
    public const ITEMS = [
        'parents_medical' => ['form' => 'C1(a)', 'group' => 'parents', 'label' => 'Parents: medical treatment, special needs and carer'],
        'parents_dental' => ['form' => 'C1(b)', 'group' => 'parents', 'label' => 'Parents: dental treatment'],
        'parents_checkup' => ['form' => 'C1(c)', 'group' => 'parents', 'label' => 'Parents: full medical check-up and vaccination', 'limit' => 1000],
        'equipment' => ['form' => 'C2', 'group' => 'equipment', 'label' => 'Basic support equipment for a disabled person in the family'],
        'study' => ['form' => 'C3(a)', 'group' => 'study', 'label' => 'Course fees, certificate to PhD (self)'],
        // C.5 iii: up to 2026, RM2,000 for courses recognised under the National Skills Development Act.
        'study_upskilling' => ['form' => 'C3', 'group' => 'study', 'label' => 'Recognised upskilling courses (self)', 'limit' => 2000, 'to' => 2026],
        'study_tvet' => ['form' => 'C3(b)', 'group' => 'study', 'label' => 'Technical and vocational (TVET) courses (self, spouse)', 'limit' => 3000, 'from' => 2027],
        'study_skills' => ['form' => 'C3(c)', 'group' => 'study', 'label' => 'Self-improvement classes (self, spouse) or tuition (child)', 'limit' => 2000, 'from' => 2027],
        'health_disease' => ['form' => 'C4(a)', 'group' => 'health', 'label' => 'Serious disease treatment'],
        'health_fertility' => ['form' => 'C4(b)', 'group' => 'health', 'label' => 'Fertility treatment'],
        'health_vaccination' => ['form' => 'C4(c)', 'group' => 'health', 'label' => 'Vaccination', 'limit' => 1000],
        'health_dental' => ['form' => 'C4(d)', 'group' => 'health', 'label' => 'Dental check-up or treatment', 'limit' => 1000],
        'breastfeeding_2026' => ['form' => 'C4', 'group' => 'breastfeeding', 'label' => 'Breastfeeding equipment (once every 2 years)', 'to' => 2026],
        'breastfeeding' => ['form' => 'C4(e)', 'group' => 'health', 'label' => 'Breastfeeding equipment (once every 2 years)', 'limit' => 1000, 'from' => 2027],
        'health_postnatal' => ['form' => 'C4(f)', 'group' => 'health', 'label' => 'Postnatal care', 'limit' => 3000, 'from' => 2027],
        'health_checkup' => ['form' => 'C4(g)', 'group' => 'health', 'label' => 'Medical check-up, mental health, disease tests', 'limit' => 1000],
        'health_learning' => ['form' => 'C4(h)', 'group' => 'health', 'label' => 'Child with learning disabilities: diagnosis and early intervention'],
        'lifestyle_reading' => ['form' => 'C5(a)', 'group' => 'lifestyle', 'label' => 'Books, magazines and newspapers'],
        'lifestyle_computer' => ['form' => 'C5(b)', 'group' => 'lifestyle', 'label' => 'Computer, smartphone or tablet'],
        'lifestyle_internet_2026' => ['form' => 'C5(c)', 'group' => 'lifestyle', 'label' => 'Internet subscription', 'to' => 2026],
        // C.6: AI software and pets are new in 2027.
        'lifestyle_internet' => ['form' => 'C5(c)', 'group' => 'lifestyle', 'label' => 'Internet, AI software and app subscriptions', 'from' => 2027],
        'lifestyle_pets' => ['form' => 'C5(d)', 'group' => 'lifestyle', 'label' => 'Pet adoption, vaccination and neutering', 'from' => 2027],
        // C.5: self-enhancement courses move from the lifestyle to the study limit in 2027.
        'lifestyle_courses' => ['form' => 'C5', 'group' => 'lifestyle', 'label' => 'Self-enhancement courses not related to work', 'to' => 2026],
        'sports_equipment' => ['form' => 'C6(a)', 'group' => 'sports', 'label' => 'Sports equipment'],
        'sports_facility' => ['form' => 'C6(b)', 'group' => 'sports', 'label' => 'Sports facility rental or entry'],
        'sports_competition' => ['form' => 'C6(c)', 'group' => 'sports', 'label' => 'Sports competition fees'],
        'sports_gym' => ['form' => 'C6(d)', 'group' => 'sports', 'label' => 'Gym membership or sports training'],
        'sports_footwear' => ['form' => 'C6(e)', 'group' => 'sports', 'label' => 'Sports footwear', 'limit' => 300, 'from' => 2027],
        'childcare' => ['form' => 'C7', 'group' => 'childcare', 'label' => 'Registered child care centre or kindergarten', 'to' => 2027],
        'sspn' => ['form' => 'C8', 'group' => 'sspn', 'label' => 'SSPN net savings (deposits less withdrawals)', 'to' => 2027],
        'alimony' => ['form' => 'C9', 'group' => 'alimony', 'label' => 'Alimony to a former wife'],
        'epf_voluntary' => ['form' => 'C10(a)', 'group' => 'insurance', 'label' => 'Voluntary EPF (with EPF from salary)', 'limit' => 4000],
        'life_insurance' => ['form' => 'C10(b)', 'group' => 'insurance', 'label' => 'Life insurance, or more voluntary EPF', 'limit' => 3000],
        'prs' => ['form' => 'C11', 'group' => 'prs', 'label' => 'Private retirement scheme and deferred annuity', 'to' => 2030],
        'medical_insurance' => ['form' => 'C12', 'group' => 'medical_insurance', 'label' => 'Education and medical insurance'],
        'socso' => ['form' => 'C13(a)', 'group' => 'socso', 'label' => 'SOCSO and EIS contributions', 'limit' => 350],
        'socso_outside_work' => ['form' => 'C13(b)', 'group' => 'socso', 'label' => 'SOCSO for injuries outside work (Lindung 24 Jam)', 'limit' => 150, 'from' => 2027],
        'green' => ['form' => 'C14', 'group' => 'green', 'label' => 'EV charging, food waste composting or grinder, home CCTV'],
        'home_loan' => ['form' => 'C15(a)', 'group' => 'home_loan', 'label' => 'First home loan interest: house up to RM500,000'],
        'home_loan_above' => ['form' => 'C15(b)', 'group' => 'home_loan', 'label' => 'First home loan interest: house RM500,001 to RM750,000', 'limit' => 5000],
        // C.8: extended for 2027 only.
        'tourism' => ['form' => 'C16', 'group' => 'tourism', 'label' => 'Entrance to tourist attractions and cultural programmes', 'to' => 2027],
        self::ZAKAT => ['form' => 'D1(a)', 'group' => self::ZAKAT, 'label' => 'Zakat paid directly, not through salary'],
    ];

    /**
     * The items that can be claimed in a year, with their own limit or else the group's (RM).
     *
     * @return list<array{key: string, form: string, group: string, label: string, limit: int|null}>
     */
    public static function items(int $year): array
    {
        $items = [];

        foreach (self::ITEMS as $key => $item) {
            if ($year >= ($item['from'] ?? self::FIRST_YEAR) && $year <= ($item['to'] ?? PHP_INT_MAX)) {
                $group = self::GROUPS[$item['group']];
                $items[] = ['key' => $key, 'form' => $item['form'], 'group' => $group['label'], 'label' => $item['label'], 'limit' => $item['limit'] ?? $group['limit']];
            }
        }

        return $items;
    }

    /**
     * How much more of an item can be claimed that year (sen), after the year's claims with this and a previous
     * employer; null when it has no limit.
     *
     * @param  Collection<int, EmployeeTaxClaim>  $claims  the employee's claims of the year
     */
    public static function left(string $key, Collection $claims): ?int
    {
        $item = self::ITEMS[$key];
        $limit = self::GROUPS[$item['group']]['limit'];

        if ($limit === null) {
            return null;
        }

        $group = $claims->filter(fn (EmployeeTaxClaim $claim) => self::ITEMS[$claim->item]['group'] === $item['group']);
        $sum = fn (Collection $claims) => $claims->sum(fn (EmployeeTaxClaim $claim) => Money::toCents($claim->amount));

        // One first home, in one price band.
        if ($item['group'] === 'home_loan' && $group->contains(fn (EmployeeTaxClaim $claim) => $claim->item !== $key)) {
            return 0;
        }

        return max(0, min($limit * 100 - $sum($group), ($item['limit'] ?? $limit) * 100 - $sum($group->where('item', $key))));
    }

    /**
     * What these claims take off the year's income (sen), within every limit; zakat is not part of it.
     *
     * @param  Collection<int, EmployeeTaxClaim>  $claims
     * @param  bool  $spouseRelief  the RM4,000 spouse relief is given, so alimony is not (E.14(ii)g)
     * @param  int  $salaryEpf  EPF taken from pay this year so far (sen): voluntary EPF shares its RM4,000 (E.13(v), TP1 C10a)
     */
    public static function total(Collection $claims, bool $spouseRelief, int $salaryEpf): int
    {
        $groups = [];

        foreach ($claims->groupBy('item') as $key => $rows) {
            $item = self::ITEMS[$key];
            $group = self::GROUPS[$item['group']];

            if ($group['limit'] === null || ($key === 'alimony' && $spouseRelief)) {
                continue;
            }

            $limit = ($item['limit'] ?? $group['limit']) * 100 - ($key === 'epf_voluntary' ? $salaryEpf : 0);
            $amount = (int) $rows->sum(fn (EmployeeTaxClaim $claim) => Money::toCents($claim->amount));
            $groups[$item['group']] = min($group['limit'] * 100, ($groups[$item['group']] ?? 0) + max(0, min($amount, $limit)));
        }

        return array_sum($groups);
    }
}
