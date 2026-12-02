<?php

namespace Tests\Feature;

use App\Mail\WelcomeUserMail;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use App\Services\UserImportService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UserImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_loan_portal_roles_default_to_clear_matches_and_never_to_super_admin(): void
    {
        $service = app(UserImportService::class);
        $all = array_keys(User::roleOptions());

        $this->assertSame('admin', $service->defaultRoleChoice('admin', $all));
        $this->assertSame('supervisor', $service->defaultRoleChoice('supervisor', $all));
        $this->assertSame('md_ceo', $service->defaultRoleChoice('md_ceo', $all));
        $this->assertSame('auditor', $service->defaultRoleChoice('audit', $all));

        foreach ([
            'super_admin',
            'relationship_manager',
            'enterprise_risk',
            'fincon',
            'disbursement_officer',
            'customer_service_officer',
            'Loan Officer',
        ] as $incoming) {
            $this->assertSame(UserImportService::ROLE_SKIP, $service->defaultRoleChoice($incoming, $all), $incoming);
            $this->assertNotSame('super_admin', $service->defaultRoleChoice($incoming, $all));
        }

        $this->assertSame(UserImportService::ROLE_SKIP, $service->defaultRoleChoice('admin', User::OPERATIONAL_ROLES));
        $this->assertSame(UserImportService::ROLE_SKIP, $service->defaultRoleChoice('super_admin', User::OPERATIONAL_ROLES));
    }

    public function test_preview_classifies_new_skipped_and_error_rows(): void
    {
        $branch = Branch::factory()->create(['name' => 'Victoria Island']);
        $existing = User::factory()->create([
            'email' => 'Already.There@Nnmfb.test',
            'staff_id' => 'EXISTING-STAFF',
            'branch_id' => $branch->id,
        ]);
        $existing->assignRole('submitter');

        $file = $this->csv([
            ['New Person', 'new.person@nnmfb.test', '08030000001', 'supervisor', 'victoria island', 'ST-NEW', 'OC-NEW', 'active'],
            ['Already There', 'already.there@nnmfb.test', '08030000002', 'supervisor', 'Victoria Island', 'ST-OTHER', 'OC-2', 'active'],
            ['Bad Email', 'not-an-email', '08030000003', 'supervisor', 'Victoria Island', 'ST-BAD', 'OC-3', 'active'],
            ['', 'missing.name@nnmfb.test', '08030000004', 'supervisor', 'Victoria Island', 'ST-NONAME', 'OC-4', 'active'],
            ['Dup First', 'dup.file@nnmfb.test', '08030000005', 'supervisor', 'Victoria Island', 'ST-D1', 'OC-5', 'active'],
            ['Dup Second', 'Dup.File@nnmfb.test', '08030000006', 'supervisor', 'Victoria Island', 'ST-D2', 'OC-6', 'active'],
            ['Loan Person', 'loan.officer@nnmfb.test', '08030000007', 'relationship_manager', 'Victoria Island', 'ST-LOAN', 'OC-7', 'active'],
            ['Unknown Branch', 'unknown.branch@nnmfb.test', '08030000008', 'supervisor', 'No Such Branch', 'ST-NOBR', 'OC-8', 'active'],
            ['Inactive Person', 'inactive.person@nnmfb.test', '08030000009', 'supervisor', 'Victoria Island', 'ST-INACT', 'OC-9', 'inactive'],
            ['Missing Status', 'missing.status@nnmfb.test', '08030000010', 'supervisor', 'Victoria Island', 'ST-NOSTAT', 'OC-10', ''],
            ['Staff Clash', 'staff.clash@nnmfb.test', '08030000011', 'supervisor', 'Victoria Island', 'existing-staff', 'OC-11', 'active'],
            ['Staff A', 'staff.a@nnmfb.test', '08030000012', 'supervisor', 'Victoria Island', 'ST-SAME', 'OC-12', 'active'],
            ['Staff B', 'staff.b@nnmfb.test', '08030000013', 'supervisor', 'Victoria Island', 'st-same', 'OC-13', 'active'],
            ['No Branch', 'no.branch@nnmfb.test', '08030000014', 'supervisor', '', 'ST-NOBRANCH', 'OC-14', 'active'],
        ]);

        $admin = $this->superAdmin();
        $this->actingAs($admin)
            ->post(route('admin.users.import.store'), ['file' => $file])
            ->assertRedirect(route('admin.users.import.preview'));

        $html = $this->actingAs($admin)
            ->get(route('admin.users.import.preview'))
            ->assertOk()
            ->assertSee('Role "relationship_manager" was skipped.')
            ->assertSee('Unknown branch "No Such Branch"')
            ->assertSee('Email already exists.')
            ->assertSee('Email is not valid.')
            ->assertSee('Name is missing.')
            ->assertSee('Duplicate email in this file')
            ->assertSee('Status is inactive, so this row was not created and no welcome email was sent.')
            ->assertSee('Status is missing.')
            ->assertSee('Staff ID already exists.')
            ->assertSee('Duplicate staff ID in this file')
            ->assertSee('OC-NEW')
            ->getContent();

        $expected = [
            'new.person@nnmfb.test' => 'new',
            'already.there@nnmfb.test' => 'skipped',
            'not-an-email' => 'error',
            'missing.name@nnmfb.test' => 'error',
            'dup.file@nnmfb.test' => 'new',
            'Dup.File@nnmfb.test' => 'error',
            'loan.officer@nnmfb.test' => 'skipped',
            'unknown.branch@nnmfb.test' => 'error',
            'inactive.person@nnmfb.test' => 'skipped',
            'missing.status@nnmfb.test' => 'error',
            'staff.clash@nnmfb.test' => 'error',
            'staff.a@nnmfb.test' => 'new',
            'staff.b@nnmfb.test' => 'error',
            'no.branch@nnmfb.test' => 'new',
        ];
        foreach ($expected as $email => $outcome) {
            $this->assertStringContainsString(
                'data-outcome="'.$outcome.'" data-email="'.$email.'"',
                $html,
                $email,
            );
        }

        $this->assertSame(1, User::query()->whereRaw('LOWER(email) = ?', ['already.there@nnmfb.test'])->count());
        $this->assertFalse(Schema::hasColumn('users', 'officer_code'));
    }

    public function test_commit_skips_existing_emails_flags_password_change_and_sends_welcome_mail(): void
    {
        Mail::fake();
        $branch = Branch::factory()->create(['name' => 'Victoria Island']);
        $existing = User::factory()->create([
            'email' => 'Already.There@Nnmfb.test',
            'name' => 'Original Name',
            'branch_id' => $branch->id,
        ]);
        $existing->assignRole('submitter');
        $oldHash = $existing->password;

        $admin = $this->superAdmin();
        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['New Person', 'new.person@nnmfb.test', '08031111111', 'supervisor', 'victoria island', 'ST-NEW', 'OC-KEEP', 'active'],
                ['Already There', 'already.there@nnmfb.test', '08032222222', 'supervisor', 'Victoria Island', 'ST-SKIP', 'OC-SKIP', 'active'],
            ]),
        ])->assertRedirect(route('admin.users.import.preview'));

        $this->actingAs($admin)
            ->post(route('admin.users.import.commit'), [
                'token' => session('user_import.upload.token'),
                'confirm' => '1',
            ])
            ->assertRedirect(route('admin.users.import.result'));

        $created = User::query()->where('email', 'new.person@nnmfb.test')->firstOrFail();
        $this->assertTrue($created->must_change_password);
        $this->assertNull($created->password_changed_at);
        $this->assertTrue($created->is_active);
        $this->assertFalse($created->is_demo);
        $this->assertSame($branch->id, $created->branch_id);
        $this->assertSame('ST-NEW', $created->staff_id);
        $this->assertTrue($created->hasRole('supervisor'));

        $existing->refresh();
        $this->assertSame('Original Name', $existing->name);
        $this->assertSame($oldHash, $existing->password);
        $this->assertSame(1, User::query()->whereRaw('LOWER(email) = ?', ['already.there@nnmfb.test'])->count());

        $plain = null;
        Mail::assertSent(WelcomeUserMail::class, function (WelcomeUserMail $mail) use (&$plain, $created) {
            if (! $mail->hasTo($created->email)) {
                return false;
            }
            $plain = $mail->temporaryPassword;

            return true;
        });
        Mail::assertNothingQueued();
        Mail::assertSent(WelcomeUserMail::class, 1);
        $this->assertNotSame('', (string) $plain);
        $this->assertTrue(Hash::check($plain, $created->password));

        $result = $this->actingAs($admin)->get(route('admin.users.import.result'))->assertOk();
        $result->assertDontSee($plain);
        $result->assertSee('data-outcome="created" data-email="new.person@nnmfb.test"', false);
        $result->assertSee('data-outcome="skipped" data-email="already.there@nnmfb.test"', false);

        $csv = $this->actingAs($admin)->get(route('admin.users.import.download'))->assertOk();
        $body = $csv->getContent();
        $this->assertStringNotContainsString($plain, $body);
        $this->assertStringContainsString('name,email,phone,role,mapped_role,branch,resolved_branch,staff_id,officer_code,status,outcome,reason,welcome_email', $body);
        $this->assertStringContainsString('OC-KEEP', $body);
        $this->assertStringContainsString('created', $body);
        $this->assertStringContainsString('sent', $body);
        $this->assertStringNotContainsString('password', strtolower($body));

        $encoded = json_encode(session('user_import.result'));
        $this->assertStringNotContainsString($plain, (string) $encoded);

        $importLog = AuditLog::query()->where('action', 'users_imported')->first();
        $this->assertNotNull($importLog);
        $this->assertSame(1, $importLog->after['created']);
        $this->assertSame(1, $importLog->after['skipped']);
        $this->assertStringNotContainsString($plain, json_encode($importLog->toArray()));

        $createdLog = AuditLog::query()->where('action', 'user_created')->where('auditable_id', $created->id)->first();
        $this->assertNotNull($createdLog);
        $this->assertTrue($createdLog->after['import']);
        $this->assertStringNotContainsString($plain, json_encode($createdLog->toArray()));

        $this->actingAs($created)
            ->get(route('dashboard'))
            ->assertRedirect(route('password.change'));

        $this->actingAs($admin)
            ->post(route('admin.users.import.commit'), [
                'token' => 'stale-token',
                'confirm' => '1',
            ])
            ->assertRedirect(route('admin.users.import.show'));
        $this->assertSame(1, User::query()->where('email', 'new.person@nnmfb.test')->count());
    }

    public function test_role_mapping_defaults_can_be_changed_or_skipped(): void
    {
        Mail::fake();
        Branch::factory()->create(['name' => 'Victoria Island']);
        $admin = $this->superAdmin();
        $service = app(UserImportService::class);

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Ada', 'ada.ft@nnmfb.test', '08030000021', 'audit', 'Victoria Island', 'ST-FT', 'OC-FT', 'active'],
                ['Bola', 'bola.loan@nnmfb.test', '08030000022', 'relationship_manager', 'Victoria Island', 'ST-LOAN', 'OC-LOAN', 'active'],
            ]),
        ])->assertRedirect(route('admin.users.import.preview'));

        $preview = $this->actingAs($admin)->get(route('admin.users.import.preview'))->assertOk();
        $preview->assertSee('value="auditor" selected', false);
        $preview->assertSee('value="'.UserImportService::ROLE_SKIP.'" selected', false);
        $preview->assertDontSee('value="super_admin" selected', false);
        $preview->assertSee('data-outcome="new" data-email="ada.ft@nnmfb.test"', false);
        $preview->assertSee('data-outcome="skipped" data-email="bola.loan@nnmfb.test"', false);

        $loanKey = $service->roleInputKey($service->normalizeRole('relationship_manager'));
        $this->actingAs($admin)->post(route('admin.users.import.refresh'), [
            'token' => session('user_import.upload.token'),
            'role_map' => [$loanKey => 'submitter'],
        ])->assertRedirect(route('admin.users.import.preview'));

        $this->actingAs($admin)
            ->get(route('admin.users.import.preview'))
            ->assertOk()
            ->assertSee('data-outcome="new" data-email="bola.loan@nnmfb.test"', false);
        $this->assertDatabaseMissing('users', ['email' => 'bola.loan@nnmfb.test']);

        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
            'role_map' => [$loanKey => 'submitter'],
        ])->assertRedirect(route('admin.users.import.result'));

        $ft = User::query()->where('email', 'ada.ft@nnmfb.test')->firstOrFail();
        $loan = User::query()->where('email', 'bola.loan@nnmfb.test')->firstOrFail();
        $this->assertTrue($ft->hasRole('auditor'));
        $this->assertTrue($loan->hasRole('submitter'));
        $this->assertTrue($ft->must_change_password);
        $this->assertTrue($loan->must_change_password);
        Mail::assertSent(WelcomeUserMail::class, 2);

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Skip Me', 'skip.me@nnmfb.test', '08030000023', 'relationship_manager', 'Victoria Island', 'ST-SKIPME', 'OC-SKIP', 'active'],
            ]),
        ]);
        $skipKey = $service->roleInputKey($service->normalizeRole('relationship_manager'));
        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
            'role_map' => [$skipKey => UserImportService::ROLE_SKIP],
        ])->assertRedirect(route('admin.users.import.result'));

        $this->assertDatabaseMissing('users', ['email' => 'skip.me@nnmfb.test']);
        Mail::assertSent(WelcomeUserMail::class, 2);
    }

    public function test_comma_separated_roles_use_one_portal_role_and_super_admin_stays_on_skip(): void
    {
        Mail::fake();
        Branch::factory()->create(['name' => 'Victoria Island']);
        $admin = $this->superAdmin();
        $service = app(UserImportService::class);

        $body = implode(',', UserImportService::HEADERS)."\n"
            ."Ada,ada.multi@nnmfb.test,0801,\"supervisor, relationship_manager\",Victoria Island,ST-MULTI,OC-1,active\n"
            ."Super Only,super.only@nnmfb.test,0802,super_admin,Victoria Island,ST-SUPER,OC-2,active\n"
            ."Two Roles,two.roles@nnmfb.test,0803,\"admin,md_ceo\",Victoria Island,ST-TWO,OC-3,active\n"
            ."Auditor,audit.person@nnmfb.test,0804,audit,Victoria Island,ST-AUD,OC-4,active\n";
        $withBom = "\xEF\xBB\xBF".$body;
        $parsed = $service->parse($withBom);
        $this->assertSame('supervisor, relationship_manager', $parsed[0]['role']);
        $this->assertSame('Victoria Island', $parsed[0]['branch']);
        $this->assertSame('active', $parsed[0]['status']);

        $unquoted = implode(',', UserImportService::HEADERS)."\n"
            ."Bola,bola.multi@nnmfb.test,0805,supervisor,customer_service_officer,Victoria Island,ST-UNQ,OC-5,active\n";
        $unquotedRow = $service->parse($unquoted)[0];
        $this->assertSame('supervisor,customer_service_officer', $unquotedRow['role']);
        $this->assertSame('Victoria Island', $unquotedRow['branch']);
        $this->assertSame('ST-UNQ', $unquotedRow['staff_id']);
        $this->assertSame('active', $unquotedRow['status']);

        try {
            $service->parse("email,name,phone,role,branch,staff_id,officer_code,status\n");
            $this->fail('A header in a different order must be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('name,email,phone,role,branch,staff_id,officer_code,status', $e->getMessage());
        }

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('loan-users.csv', $withBom),
        ])->assertRedirect(route('admin.users.import.preview'));

        $preview = $this->actingAs($admin)->get(route('admin.users.import.preview'))->assertOk();
        $preview->assertSee('value="supervisor" selected', false);
        $preview->assertSee('value="auditor" selected', false);
        $preview->assertSee('value="admin" selected', false);
        $preview->assertSee('value="md_ceo" selected', false);
        $preview->assertDontSee('value="super_admin" selected', false);
        $preview->assertSee('Super Admin is never selected automatically.');
        $preview->assertSee('data-outcome="new" data-email="ada.multi@nnmfb.test"', false);
        $preview->assertSee('data-outcome="skipped" data-email="super.only@nnmfb.test"', false);
        $preview->assertSee('data-outcome="error" data-email="two.roles@nnmfb.test"', false);
        $preview->assertSee('data-outcome="new" data-email="audit.person@nnmfb.test"', false);
        $preview->assertSee('more than one portal role');

        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
        ])->assertRedirect(route('admin.users.import.result'));

        $ada = User::query()->where('email', 'ada.multi@nnmfb.test')->firstOrFail();
        $this->assertTrue($ada->hasRole('supervisor'));
        $this->assertFalse($ada->hasRole('super_admin'));
        $this->assertTrue($ada->must_change_password);
        $auditor = User::query()->where('email', 'audit.person@nnmfb.test')->firstOrFail();
        $this->assertTrue($auditor->hasRole('auditor'));
        $this->assertDatabaseMissing('users', ['email' => 'super.only@nnmfb.test']);
        $this->assertDatabaseMissing('users', ['email' => 'two.roles@nnmfb.test']);
        Mail::assertSent(WelcomeUserMail::class, 2);
    }

    public function test_unknown_branch_uses_the_selected_fallback(): void
    {
        Mail::fake();
        $known = Branch::factory()->create(['name' => 'Apapa']);
        Branch::factory()->create(['name' => 'Victoria Island']);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Branch Person', 'branch.person@nnmfb.test', '08030000031', 'supervisor', 'Not A Branch', 'ST-BR', 'OC-BR', 'active'],
            ]),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.import.preview'))
            ->assertOk()
            ->assertSee('data-outcome="error" data-email="branch.person@nnmfb.test"', false);

        $this->actingAs($admin)->post(route('admin.users.import.refresh'), [
            'token' => session('user_import.upload.token'),
            'branch_fallback' => $known->id,
        ])->assertRedirect(route('admin.users.import.preview'));

        $this->actingAs($admin)
            ->get(route('admin.users.import.preview'))
            ->assertOk()
            ->assertSee('data-outcome="new" data-email="branch.person@nnmfb.test"', false)
            ->assertSee('using Apapa');

        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
            'branch_fallback' => $known->id,
        ])->assertRedirect(route('admin.users.import.result'));

        $user = User::query()->where('email', 'branch.person@nnmfb.test')->firstOrFail();
        $this->assertSame($known->id, $user->branch_id);
        $this->assertTrue($user->must_change_password);
    }

    public function test_inactive_rows_are_skipped_and_get_no_welcome_email(): void
    {
        Mail::fake();
        Branch::factory()->create(['name' => 'Victoria Island']);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Inactive Person', 'inactive.person@nnmfb.test', '08030000041', 'submitter', 'Victoria Island', 'ST-OFF', 'OC-OFF', 'Inactive'],
                ['Disabled Person', 'disabled.person@nnmfb.test', '08030000042', 'submitter', 'Victoria Island', 'ST-DIS', 'OC-DIS', 'disabled'],
            ]),
        ]);

        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
        ])->assertRedirect(route('admin.users.import.result'));

        $this->assertDatabaseMissing('users', ['email' => 'inactive.person@nnmfb.test']);
        $this->assertDatabaseMissing('users', ['email' => 'disabled.person@nnmfb.test']);
        Mail::assertNothingSent();

        $this->actingAs($admin)
            ->get(route('admin.users.import.result'))
            ->assertOk()
            ->assertSee('data-outcome="skipped" data-email="inactive.person@nnmfb.test"', false)
            ->assertSee('data-outcome="failed" data-email="disabled.person@nnmfb.test"', false)
            ->assertSee('Unrecognized status "disabled"')
            ->assertSee('not_sent');
    }

    public function test_welcome_mail_failure_does_not_stop_the_batch_and_is_reported(): void
    {
        $this->useFailingMailTransport();
        Branch::factory()->create(['name' => 'Victoria Island']);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['First', 'first.mail@nnmfb.test', '08030000051', 'supervisor', 'Victoria Island', 'ST-M1', 'OC-M1', 'active'],
                ['Second', 'second.mail@nnmfb.test', '08030000052', 'audit', 'Victoria Island', 'ST-M2', 'OC-M2', 'active'],
            ]),
        ]);

        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
        ])->assertRedirect(route('admin.users.import.result'));

        $first = User::query()->where('email', 'first.mail@nnmfb.test')->firstOrFail();
        $second = User::query()->where('email', 'second.mail@nnmfb.test')->firstOrFail();
        $this->assertTrue($first->must_change_password);
        $this->assertTrue($second->must_change_password);
        $this->assertTrue($second->hasRole('auditor'));

        $result = session('user_import.result');
        $this->assertSame(2, $result['counts']['created']);
        $this->assertSame(2, $result['counts']['welcome_failed']);
        $this->assertEqualsCanonicalizing(
            ['first.mail@nnmfb.test', 'second.mail@nnmfb.test'],
            $result['welcome_failed_emails'],
        );

        $page = $this->actingAs($admin)->get(route('admin.users.import.result'))->assertOk();
        $page->assertSee('first.mail@nnmfb.test');
        $page->assertSee('second.mail@nnmfb.test');
        $page->assertSee('could not be sent');

        $csv = $this->actingAs($admin)->get(route('admin.users.import.download'))->getContent();
        $this->assertStringContainsString('first.mail@nnmfb.test', $csv);
        $this->assertStringContainsString('failed', $csv);
        $this->assertStringNotContainsString('password', strtolower($csv));
    }

    public function test_confirm_is_required_before_anyone_is_created(): void
    {
        Mail::fake();
        Branch::factory()->create(['name' => 'Victoria Island']);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Held', 'held.person@nnmfb.test', '08030000061', 'md_ceo', 'Victoria Island', 'ST-HELD', 'OC-HELD', 'active'],
            ]),
        ]);

        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
        ])->assertRedirect(route('admin.users.import.preview'))
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseMissing('users', ['email' => 'held.person@nnmfb.test']);
        Mail::assertNothingSent();
        $this->assertNotEmpty(session('user_import.upload.token'));
    }

    public function test_template_download_and_rejected_workbooks(): void
    {
        $admin = $this->admin();
        $template = $this->actingAs($admin)->get(route('admin.users.import.template'))->assertOk();
        $this->assertStringContainsString(
            'name,email,phone,role,branch,staff_id,officer_code,status',
            $template->getContent(),
        );

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => UploadedFile::fake()->create('staff.xlsx', 20, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ])->assertSessionHasErrors('file');

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('renamed.csv', "PK\x03\x04fake"),
        ])->assertSessionHasErrors('file');

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('bad.csv', "name,email\nA,a@nnmfb.test\n"),
        ])->assertSessionHasErrors('file');
    }

    public function test_only_super_admin_and_admin_can_import_and_admin_cannot_assign_privileged_roles(): void
    {
        Mail::fake();
        Branch::factory()->create(['name' => 'Victoria Island']);

        $this->get(route('admin.users.import.show'))->assertRedirect(route('login'));

        foreach (['submitter', 'ft_officer', 'auditor', 'supervisor', 'md_ceo'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);
            $this->actingAs($user)->get(route('admin.users.import.show'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.users.import.store'), [
                'file' => $this->csv([
                    ['Person', 'person@nnmfb.test', '08030000071', 'Admin', 'Victoria Island', 'ST-AUTH', 'OC-AUTH', 'active'],
                ]),
            ])->assertForbidden();
            $this->actingAs($user)->get(route('admin.users.import.template'))->assertForbidden();
        }

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.users.import.show'))->assertOk();
        $this->actingAs($this->superAdmin())->get(route('admin.users.import.show'))->assertOk();

        $this->actingAs($admin)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Person', 'person@nnmfb.test', '08030000071', 'Admin', 'Victoria Island', 'ST-AUTH', 'OC-AUTH', 'active'],
            ]),
        ])->assertRedirect(route('admin.users.import.preview'));

        $this->actingAs($admin)
            ->get(route('admin.users.import.preview'))
            ->assertOk()
            ->assertSee('which you cannot assign');

        $service = app(UserImportService::class);
        $key = $service->roleInputKey($service->normalizeRole('Admin'));
        $this->actingAs($admin)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
            'role_map' => [$key => 'super_admin'],
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'person@nnmfb.test']);

        $super = $this->superAdmin();
        $this->actingAs($super)->post(route('admin.users.import.store'), [
            'file' => $this->csv([
                ['Portal Admin', 'portal.admin@nnmfb.test', '08030000072', 'Admin', 'Victoria Island', 'ST-PADM', 'OC-PADM', 'active'],
            ]),
        ]);
        $this->actingAs($super)->post(route('admin.users.import.commit'), [
            'token' => session('user_import.upload.token'),
            'confirm' => '1',
        ])->assertRedirect(route('admin.users.import.result'));

        $created = User::query()->where('email', 'portal.admin@nnmfb.test')->firstOrFail();
        $this->assertTrue($created->hasRole('admin'));
        $this->assertTrue($created->must_change_password);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('super_admin');

        return $user;
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function csv(array $rows): UploadedFile
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, UserImportService::HEADERS);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $contents = stream_get_contents($handle);
        fclose($handle);

        return UploadedFile::fake()->createWithContent('loan-users.csv', $contents === false ? '' : $contents);
    }
}
