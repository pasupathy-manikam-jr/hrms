<?php

namespace App\Http\Controllers;

use App\Models\ContactMessage;
use App\Models\CustomPage;
use App\Models\LandingPageSetting;
use App\Models\NewsletterSubscriber;
use App\Models\Setting;
use App\Support\HtmlSanitizer;
use App\Support\Money;
use App\Support\Statutory\SamplePayslip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LandingController extends Controller
{
    /**
     * The public landing page, rendered from the saved Landing Page settings.
     */
    public function home(): Response|RedirectResponse
    {
        if ($contact = array_filter(config('app.sales'))) {
            return Inertia::render('sales', [
                'whatsapp' => preg_replace('/\D/', '', $contact['whatsapp'] ?? ''),
                'email' => $contact['email'] ?? '',
                'demo' => (bool) config('app.demo_logins'),
                'payslip' => SamplePayslip::january2027(650000, 300000, 'married_working', 2),
            ]);
        }

        if (! Setting::get('landingPageEnabled')) {
            return redirect()->route('login');
        }

        return Inertia::render('welcome', [
            'landing' => LandingPageSetting::content(),
            'customPages' => CustomPage::links(),
        ]);
    }

    /**
     * The sales page's payslip for the figures a visitor typed.
     */
    public function samplePayslip(Request $request): JsonResponse
    {
        $input = $request->validate([
            'salary' => ['required', 'numeric', 'between:0,100000'],
            'bonus' => ['required', 'numeric', 'between:0,500000'],
            'family' => ['required', Rule::in(SamplePayslip::FAMILIES)],
            'children' => ['required', 'integer', 'between:0,15'],
        ]);

        return response()->json(SamplePayslip::january2027(Money::toCents($input['salary']), Money::toCents($input['bonus']), $input['family'], (int) $input['children']));
    }

    /**
     * An active custom page inside the landing header and footer; its HTML is allow-list sanitized.
     */
    public function page(string $slug): Response
    {
        $page = CustomPage::query()->where('slug', $slug)->where('is_active', true)->firstOrFail();
        $landing = LandingPageSetting::content();

        return Inertia::render('custom-page', [
            'page' => [
                'title' => $page->title,
                'content' => HtmlSanitizer::clean($page->content),
                'meta_title' => $page->meta_title,
                'meta_description' => $page->meta_description,
            ],
            'footer' => $landing['section_visibility']['footer'] ? $landing['sections']['footer'] : null,
            'customPages' => CustomPage::links(),
        ]);
    }

    /**
     * Store a message sent from the landing page contact form.
     */
    public function contact(Request $request): RedirectResponse
    {
        ContactMessage::create($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
        ]));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Thanks! Your message has been sent.')]);

        return back();
    }

    /**
     * Subscribe an email address to the newsletter.
     */
    public function subscribe(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        NewsletterSubscriber::firstOrCreate($validated);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Thanks for subscribing!')]);

        return back();
    }
}
