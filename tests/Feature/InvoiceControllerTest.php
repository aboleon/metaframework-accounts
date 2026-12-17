<?php

declare(strict_types=1);

namespace MetaFramework\Accounts\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use MetaFramework\Accounts\Http\Controllers\InvoiceController;
use MetaFramework\Accounts\Models\AccountAgent;
use MetaFramework\Accounts\Models\Invoice;
use MetaFramework\Accounts\Models\Vat;
use MetaFramework\Accounts\Tests\Feature\Concerns\InteractsWithAccountsControllerData;
use MetaFramework\Accounts\Tests\TestCase;
use MetaFramework\Inputable\InputableServiceProvider;
use MetaFramework\Mailer\Mail\MailerMail;
use MetaFramework\ServiceProvider as MetaFrameworkServiceProvider;
use MetaFramework\Services\SqlQueryService;
use MetaFramework\Support\SupportServiceProvider;

class InvoiceControllerTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAccountsControllerData;

    public function test_index_returns_view_and_applies_paid_alias_filter(): void
    {
        $docType = $this->seedCashflowDocType([
            'id' => 5,
            'slug' => 'invoice',
            'name' => 'Invoice',
            'admin_name' => 'Invoice',
        ]);
        $client = $this->createAccount();
        $operator = $this->createSystemUser();

        $paidInvoice = $this->createInvoice([
            'account' => $client,
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 201,
            'paid' => 1,
            'amount' => 100,
            'vat' => 20,
        ]);
        $this->createInvoice([
            'account' => $client,
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 202,
            'paid' => null,
            'amount' => 200,
            'vat' => 40,
        ]);

        $request = Request::create('/mfw-accounts/invoices', 'GET', [
            'paid' => 'paid',
            'sort_by' => 'invoice_id',
            'sort_dir' => 'asc',
        ]);
        $this->app->instance('request', $request);

        $view = (new InvoiceController)->index($this->app->make(SqlQueryService::class));

        $this->assertInstanceOf(View::class, $view);
        $this->assertSame('mfw-accounts::invoices.index', $view->name());

        $data = $view->getData();
        $this->assertSame(1, $data['invoices']->total());
        $this->assertSame($paidInvoice->id, $data['invoices']->first()->id);
        $this->assertSame(1, $data['total']);
        $this->assertArrayHasKey($docType->id, $data['doc_types']);
    }

    public function test_index_search_matches_invoice_text_lines_and_client_and_combines_with_filters(): void
    {
        $docType = $this->seedCashflowDocType([
            'id' => 5,
            'slug' => 'invoice',
            'name' => 'Invoice',
            'admin_name' => 'Invoice',
        ]);
        $client = $this->createAccount([
            'first_name' => 'Searchable',
            'last_name' => 'Client',
        ]);
        $operator = $this->createSystemUser();

        $invoice = $this->createInvoice([
            'account' => $client,
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 203,
            'paid' => 1,
            'title' => 'Ordinary title',
            'notes' => 'Important note',
        ]);
        $invoice->details()->create([
            'content' => 'Special line item',
            'quantity' => 1,
            'amount' => 1,
            'vat' => 0,
        ]);
        $this->createInvoice([
            'account' => $client,
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 204,
            'paid' => null,
            'title' => 'Special title',
        ]);

        $request = Request::create('/mfw-accounts/invoices', 'GET', [
            'search' => 'special',
            'paid' => 'paid',
        ]);
        $this->app->instance('request', $request);

        $view = (new InvoiceController)->index($this->app->make(SqlQueryService::class));

        $invoices = $view->getData()['invoices'];
        $this->assertSame(1, $invoices->total());
        $this->assertSame($invoice->id, $invoices->first()->id);

        $request->query->set('search', 'Searchable');
        $view = (new InvoiceController)->index($this->app->make(SqlQueryService::class));

        $this->assertSame($invoice->id, $view->getData()['invoices']->first()->id);
    }

    public function test_sql_query_context_can_filter_the_regular_invoice_index(): void
    {
        $docType = $this->seedCashflowDocType([
            'id' => 5,
            'slug' => 'invoice',
            'name' => 'Invoice',
            'admin_name' => 'Invoice',
        ]);
        $operator = $this->createSystemUser();
        $firstMatchingInvoice = $this->createInvoice([
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 301,
            'duplicata' => 1,
        ]);
        $secondMatchingInvoice = $this->createInvoice([
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 302,
        ]);
        $this->createInvoice([
            'operator' => $operator,
            'doc_type' => $docType->id,
            'document_id' => 303,
        ]);
        $token = 'invoice-index-context';
        session()->put('mfw.sql_query.contexts.' . $token, [
            'query' => sprintf(
                'SELECT id FROM mfw_accounts_invoices WHERE id IN (%d, %d) ORDER BY document_id ASC',
                $firstMatchingInvoice->id,
                $secondMatchingInvoice->id,
            ),
            'affects_index' => true,
        ]);
        $request = Request::create('/mfw-accounts/invoices', 'GET', [
            'mfw_sql_query' => $token,
        ]);
        $route = $this->app['router']->getRoutes()->getByName('mfw-accounts.invoices.index');
        $request->setRouteResolver(static fn () => $route);
        $this->app->instance('request', $request);

        $view = (new InvoiceController)->index($this->app->make(SqlQueryService::class));

        $invoices = $view->getData()['invoices'];
        $this->assertSame(2, $invoices->total());
        $this->assertSame(2, $invoices->perPage());
        $this->assertSame([
            $firstMatchingInvoice->id,
            $secondMatchingInvoice->id,
        ], $invoices->pluck('id')->all());
    }

    public function test_store_creates_invoice_and_redirects_to_edit(): void
    {
        $this->actingAs($this->createSystemUser());
        $client = $this->createAccount();
        $docType = $this->seedCashflowDocType([
            'id' => 5,
            'slug' => 'invoice',
            'name' => 'Invoice',
            'admin_name' => 'Invoice',
        ]);

        // Work around current nextDocumentId() behavior that relies on an existing invoice row.
        $this->createInvoice([
            'account' => $client,
            'operator' => auth()->user(),
            'doc_type' => $docType->id,
            'document_id' => 1,
        ]);

        $response = $this->post(route('mfw-accounts.invoices.store'), [
            'account_id' => $client->id,
            'doc_type' => $docType->id,
            'pdf_locale' => 'bg',
        ]);

        $invoice = Invoice::query()->latest('id')->first();

        $this->assertNotNull($invoice);
        $response->assertRedirect(route('mfw-accounts.invoices.edit', $invoice));
        $response->assertSessionHas('session_message');
        $this->assertSame($client->id, (int) $invoice->account_id);
        $this->assertSame($docType->id, (int) $invoice->doc_type);
        $this->assertSame('bg', $invoice->pdf_locale);
    }

    public function test_store_validates_payload(): void
    {
        $this->actingAs($this->createSystemUser());

        $response = $this->from('/fake-invoices-create')
            ->post(route('mfw-accounts.invoices.store'), [
                'account_id' => 99999,
                'doc_type' => 99999,
            ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['account_id', 'doc_type']);
    }

    public function test_edit_returns_view_with_invoice_context(): void
    {
        $docType = $this->seedCashflowDocType([
            'id' => 5,
            'slug' => 'invoice',
            'name' => 'Invoice',
            'admin_name' => 'Invoice',
        ]);
        $this->seedCurrency(['id' => 1, 'name' => 'Euro', 'code' => 'EUR', 'sign' => 'EUR']);

        $invoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 210,
        ]);

        $view = (new InvoiceController)->edit($invoice);

        $this->assertInstanceOf(View::class, $view);
        $this->assertSame('mfw-accounts::invoices.edit', $view->name());

        $data = $view->getData();
        $this->assertSame($invoice->id, $data['data']->id);
        $this->assertSame($invoice->account_id, $data['client']->id);
        $this->assertArrayHasKey('accessor', $data);
        $this->assertArrayHasKey('expenseAccessor', $data);
        $this->assertArrayHasKey('bank_accounts', $data);
    }

    private function createInvoiceForEdit(): Invoice
    {
        $this->app->register(MetaFrameworkServiceProvider::class);
        $this->app->register(SupportServiceProvider::class);
        $this->app->register(InputableServiceProvider::class);
        view()->addLocation(__DIR__ . '/../stubs/views');
        Blade::anonymousComponentPath(__DIR__ . '/../stubs/views/components');
        Cache::forget('vats');
        Cache::forget('default_vat_rate');
        $publicPath = storage_path('framework/testing/public');
        $this->app->usePublicPath($publicPath);
        File::ensureDirectoryExists($publicPath . '/vendor/mfw-accounts/css');
        File::put($publicPath . '/vendor/mfw-accounts/css/panel.css', '');

        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType([
            'id' => 5,
            'slug' => 'invoice',
            'name' => 'Invoice',
            'admin_name' => 'Invoice',
        ]);
        $this->seedCurrency(['id' => 1, 'name' => 'Euro', 'code' => 'EUR', 'sign' => 'EUR']);
        $vat = Vat::query()->create(['rate' => 20, 'default' => 1]);

        return $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 211,
            'amount' => 300,
            'vat' => 60,
            'vat_id' => $vat->id,
        ]);
    }

    public function test_invoice_modal_sends_separately_to_selected_registered_agents(): void
    {
        Mail::fake();
        $this->actingAs($this->createSystemUser());
        $invoice = $this->createInvoice();
        $client = $invoice->client;
        $first = $client->agents()->save(new AccountAgent(['email' => 'first@example.com', 'first_name' => 'Alice']));
        $second = $client->agents()->save(new AccountAgent(['email' => 'second@example.com', 'first_name' => 'Bob']));
        $client->agents()->save(new AccountAgent(['email' => 'random_fake@example.com']));
        $other = $this->createAccount()->agents()->save(new AccountAgent(['email' => 'other@example.com']));
        $url = route('mfw-accounts.ajax');
        $this->postJson($url, ['action' => 'validateAccountEmail', 'hash' => $invoice->hash])
            ->assertOk()->assertJsonCount(3, 'data.recipients')
            ->assertJsonPath('data.recipients.0.main', true)
            ->assertJsonPath('data.recipients.0.email', $client->email)
            ->assertJsonFragment(['email' => $first->email])
            ->assertJsonFragment(['email' => $second->email]);

        $send = ['action' => 'sendInvoiceFromModal', 'hash' => $invoice->hash];
        $this->postJson($url, $send + ['recipient_ids' => []])->assertUnprocessable();
        $this->postJson($url, $send + ['recipient_ids' => [$first->id, $other->id]])->assertJsonPath('error', true);
        Mail::assertNothingSent();
        $this->assertNull($invoice->refresh()->sent_at);

        $this->postJson($url, $send + ['recipient_ids' => [(string) $first->id, (string) $second->id]])->assertOk();
        Mail::assertSentCount(2);
        foreach ([$first, $second] as $agent) {
            Mail::assertSent(MailerMail::class, function (MailerMail $mail) use ($agent): bool {
                return $mail->build()->hasTo($agent->email) && count($mail->to) === 1;
            });
        }
        $this->assertNotNull($invoice->refresh()->sent_at);

    }

    public function test_invoice_mail_defaults_to_main_and_allows_agents_when_main_is_invalid(): void
    {
        Mail::fake();
        $this->actingAs($this->createSystemUser());
        $invoice = $this->createInvoice();
        $client = $invoice->client;
        $agent = $client->agents()->save(new AccountAgent(['email' => 'agent@example.com']));
        $url = route('mfw-accounts.ajax');
        $send = ['action' => 'sendInvoiceFromModal', 'hash' => $invoice->hash];
        $this->postJson($url, $send)->assertOk();
        Mail::assertSentCount(1);
        Mail::assertSent(MailerMail::class, fn (MailerMail $mail): bool => $mail->build()->hasTo($client->email));

        Mail::fake();
        $this->postJson($url, $send + ['recipient_ids' => [$client->id, $agent->id]])->assertOk();
        Mail::assertSentCount(2);

        Mail::fake();
        $client->forceFill(['email' => null])->save();
        $this->postJson($url, $send)->assertJsonPath('error', true);
        Mail::assertNothingSent();
        $this->postJson($url, $send + ['recipient_ids' => [$agent->id]])->assertOk();
        Mail::assertSentCount(1);
        Mail::assertSent(MailerMail::class, fn (MailerMail $mail): bool => $mail->build()->hasTo($agent->email));
    }

    public function test_ajax_payment_selection_survives_reload(): void
    {
        $invoice = $this->createInvoiceForEdit();

        foreach (['date_paid', 'upon_receival', 'upon_receival', 'date_before'] as $selection) {
            $this->postJson(route('mfw-accounts.ajax'), $this->validUpdatePayload($invoice, [
                'object' => 'Invoices',
                'ajax_action' => 'process',
                'object_id' => $invoice->id,
                'id' => $invoice->id,
                'paid' => $selection,
                'date_paid' => '23/02/2026',
                'date_before' => $selection === 'date_paid' ? null : '28/02/2026',
            ]))->assertOk();

            $invoice->refresh();
            $this->assertSame($selection === 'date_paid' ? '1' : null, $invoice->paid);
            $this->assertSame($selection === 'date_paid' ? '2026-02-23' : null, $invoice->getRawOriginal('date_paid'));
            $this->assertSame($selection === 'date_before' ? '2026-02-28' : null, $invoice->getRawOriginal('date_before'));

            $response = $this->get(route('mfw-accounts.invoices.edit', $invoice))->assertOk();
            $dom = new \DOMDocument;
            $dom->loadHTML($response->getContent(), LIBXML_NOERROR);
            $checked = (new \DOMXPath($dom))->query('//input[@name="paid" and @checked]');
            $this->assertSame(1, $checked->length);
            $this->assertSame($selection, $checked->item(0)->getAttribute('value'));
        }
    }

    public function test_edit_route_renders_invoice_line_delete_modals_with_matching_table_columns(): void
    {
        $invoice = $this->createInvoiceForEdit();

        $invoice->details()->createMany([
            [
                'content' => 'First service',
                'quantity' => 1,
                'amount' => 100,
                'vat' => 20,
                'vat_id' => $invoice->vat_id,
            ],
            [
                'content' => 'Second service',
                'quantity' => 2,
                'amount' => 200,
                'vat' => 40,
                'vat_id' => $invoice->vat_id,
            ],
        ]);

        $response = $this->get(route('mfw-accounts.invoices.edit', $invoice));

        $response->assertOk();
        $response->assertViewIs('mfw-accounts::invoices.edit');

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($dom);
        $headerCells = $xpath->query('//table[@id="callContainer"]/thead/tr/*[self::th or self::td]');
        $rows = $xpath->query('//table[@id="callContainer"]/tbody/tr');

        $this->assertSame(7, $headerCells?->length);
        $this->assertSame(2, $rows?->length);

        foreach ($rows as $index => $row) {
            $cells = $xpath->query('./*[self::th or self::td]', $row);
            $actionCell = $cells?->item(6);
            $actionHtml = $actionCell ? $dom->saveHTML($actionCell) : '';

            $this->assertSame('invoice-line-' . $index, $row->getAttribute('id'));
            $this->assertSame($headerCells?->length, $cells?->length);
            $this->assertStringContainsString('data-bs-target="#mfw-simple-modal"', $actionHtml);
            $this->assertStringContainsString('data-modal-id="delete_invoice_line"', $actionHtml);
            $this->assertStringContainsString('data-callback="bindDeleteInvoiceLineFromModal"', $actionHtml);
            $this->assertStringContainsString('data-identifier="#invoice-line-' . $index . '"', $actionHtml);
            $this->assertStringContainsString('bi bi-trash-fill', $actionHtml);
        }
    }

    public function test_update_validates_payload(): void
    {
        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice']);
        $invoice = $this->createInvoice(['doc_type' => $docType->id]);

        $response = $this->from(route('mfw-accounts.invoices.edit', $invoice))
            ->put(route('mfw-accounts.invoices.update', $invoice), [
                'account_id' => 99999,
                'doc_type' => 99999,
                'invoice_date' => '',
                'currency' => 'abc',
                'amount' => ['not-a-number'],
                'vat' => ['not-a-number'],
                'quantity' => ['not-a-number'],
            ]);

        $response->assertRedirect(route('mfw-accounts.invoices.edit', $invoice));
        $response->assertSessionHasErrors(['account_id', 'doc_type', 'invoice_date', 'currency', 'amount.0', 'vat.0', 'quantity.0']);
    }

    public function test_update_rejects_multiline_quantity_lower_than_one(): void
    {
        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice']);
        $invoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 255,
        ]);

        $response = $this->from(route('mfw-accounts.invoices.edit', $invoice))
            ->put(route('mfw-accounts.invoices.update', $invoice), $this->validUpdatePayload($invoice, [
                'amount' => [100, 5000],
                'vat' => [0, 0],
                'quantity' => [1, -1],
                'content' => ['Line A', 'Avans'],
            ]));

        $response->assertRedirect(route('mfw-accounts.invoices.edit', $invoice));
        $response->assertSessionHasErrors(['quantity.1']);
        $this->assertSame(0, $invoice->details()->count());
    }

    public function test_ajax_process_rejects_multiline_quantity_lower_than_one(): void
    {
        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice']);
        $invoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 256,
        ]);

        $response = $this->postJson(route('mfw-accounts.ajax'), array_merge(
            $this->validUpdatePayload($invoice, [
                'amount' => [100, 5000],
                'vat' => [0, 0],
                'quantity' => [1, -1],
                'content' => ['Line A', 'Avans'],
            ]),
            [
                'object' => 'Invoices',
                'ajax_action' => 'process',
                'object_id' => $invoice->id,
                'id' => $invoice->id,
            ],
        ));

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['quantity.1']);
        $this->assertSame(0, $invoice->details()->count());
    }

    public function test_update_updates_single_line_invoice_and_sets_date_paid(): void
    {
        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice']);
        $invoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 250,
            'paid' => null,
        ]);

        $response = $this->put(route('mfw-accounts.invoices.update', $invoice), $this->validUpdatePayload($invoice, [
            'title' => 'Updated title',
            'paid' => 'date_paid',
            'amount' => [150],
            'vat' => [30],
            'content' => ['Consulting'],
            'quantity' => [1],
        ]));

        $response->assertRedirect(route('mfw-accounts.invoices.edit', $invoice));
        $response->assertSessionHas('session_message');

        $invoice->refresh();
        $this->assertSame('Updated title', $invoice->title);
        $this->assertSame(150.0, (float) $invoice->amount);
        $this->assertSame(30.0, (float) $invoice->vat);
        $this->assertSame(1, (int) $invoice->paid);
        $this->assertNotNull($invoice->date_paid);
    }

    public function test_update_creates_multiline_details_and_aggregates_totals(): void
    {
        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice']);
        $invoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 260,
        ]);

        $response = $this->put(route('mfw-accounts.invoices.update', $invoice), $this->validUpdatePayload($invoice, [
            'amount' => [100, 50],
            'vat' => [20, 10],
            'quantity' => [1, 2],
            'content' => ['Line A', 'Line B'],
        ]));

        $response->assertRedirect(route('mfw-accounts.invoices.edit', $invoice));

        $invoice->refresh();
        $this->assertSame(150.0, (float) $invoice->amount);
        $this->assertSame(30.0, (float) $invoice->vat);
        $this->assertSame(2, $invoice->details()->count());
    }

    public function test_update_syncs_expense_associations_for_paid_invoice(): void
    {
        $this->actingAs($this->createSystemUser());
        $docType = $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice']);
        $invoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 270,
            'paid' => null,
        ]);
        $expenseInvoice = $this->createInvoice([
            'doc_type' => $docType->id,
            'document_id' => 271,
            'paid' => 1,
        ]);

        $response = $this->put(route('mfw-accounts.invoices.update', $invoice), $this->validUpdatePayload($invoice, [
            'paid' => 'date_paid',
            'expense_associations' => [$expenseInvoice->id],
            'amount' => [100],
            'vat' => [20],
        ]));

        $response->assertRedirect(route('mfw-accounts.invoices.edit', $invoice));

        $this->assertDatabaseHas('mfw_accounts_invoice_expense_associations', [
            'parent_invoice_id' => $invoice->id,
            'associated_invoice_id' => $expenseInvoice->id,
        ]);
    }

    public function test_duplicate_creates_duplicata_invoice(): void
    {
        $this->actingAs($this->createSystemUser());
        $this->seedCashflowDocType(['id' => 5, 'slug' => 'invoice', 'name' => 'Invoice']);
        $duplicataType = $this->seedCashflowDocType(['slug' => 'duplicata', 'name' => 'Duplicata']);
        $invoice = $this->createInvoice([
            'doc_type' => 5,
            'document_id' => 300,
            'hash' => str_repeat('a', 40),
        ]);

        $response = $this->post(route('mfw-accounts.invoices.duplicate', $invoice));

        $duplicate = Invoice::query()->where('duplicata', 1)->latest('id')->first();

        $this->assertNotNull($duplicate);
        $response->assertRedirect(route('mfw-accounts.invoices.edit', $duplicate));
        $this->assertSame($invoice->document_id, (int) $duplicate->document_id);
        $this->assertSame($invoice->account_id, (int) $duplicate->account_id);
        $this->assertSame($duplicataType->id, (int) $duplicate->doc_type);
        $this->assertNotSame($invoice->hash, $duplicate->hash);
    }

    public function test_mail_preview_returns_view_and_sets_invoice_locale(): void
    {
        $this->seedCurrency(['id' => 1, 'name' => 'Euro', 'code' => 'EUR', 'sign' => 'EUR']);

        $invoice = $this->createInvoice([
            'document_id' => 400,
            'hash' => str_repeat('b', 40),
            'pdf_locale' => 'bg',
        ]);

        app()->setLocale('fr');

        $view = (new InvoiceController)->mailPreview($invoice->hash);

        $this->assertInstanceOf(View::class, $view);
        $this->assertSame('mfw-accounts::mails.invoice', $view->name());
        $this->assertSame('bg', app()->getLocale());
        $data = $view->getData();
        $this->assertSame($invoice->id, $data['invoice']->id);
        $this->assertSame('bg', $data['locale']);
        $this->assertNotEmpty($data['pdf_url']);
    }

    public function test_mail_preview_renders_single_line_total_using_quantity_without_redividing_casted_prices(): void
    {
        $this->seedCurrency(['id' => 1, 'name' => 'Euro', 'code' => 'EUR', 'sign' => 'EUR']);
        Blade::anonymousComponentPath(__DIR__ . '/../stubs/views/components');

        $invoice = $this->createInvoice([
            'document_id' => 401,
            'hash' => str_repeat('c', 40),
            'pdf_locale' => 'fr',
            'amount' => 311,
            'quantity' => 2,
            'vat' => 0,
        ]);

        $view = (new InvoiceController)->mailPreview($invoice->hash);
        $html = $view->render();

        $this->assertStringContainsString('622 EUR', $html);
        $this->assertStringNotContainsString('3,11 EUR', $html);
    }

    private function validUpdatePayload(Invoice $invoice, array $overrides = []): array
    {
        $payload = [
            'account_id' => $invoice->account_id,
            'doc_type' => $invoice->doc_type,
            'document_id' => $invoice->document_id,
            'invoice_date' => '23/02/2026',
            'currency' => (int) $invoice->currency,
            'title' => $invoice->title,
            'notes' => 'Updated notes',
            'pdf_locale' => 'fr',
            'paid' => null,
            'amount' => [100],
            'vat' => [20],
            'vat_id' => [null],
            'quantity' => [1],
            'content' => ['Line'],
        ];

        return array_replace($payload, $overrides);
    }
}
