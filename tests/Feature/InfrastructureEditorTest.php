<?php

namespace Tests\Feature;

use App\Models\{AnyConnectInstance, IpsecInstance, ManagedServer, ProxyServer, ServerTunnel, SmartDnsInstance, User};
use App\Services\{NodeCertificateEditor, PanelHostResources};
use Illuminate\Support\Facades\{Crypt, DB, Schema};
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InfrastructureEditorTest extends TestCase
{
    private const API = '/api/admin/infrastructure/';
    private const COPY = self::API.'copy/server/1/password';
    private const PAIR = ['cert_content'=>"-----BEGIN CERTIFICATE-----\nQUJD\n-----END CERTIFICATE-----", 'key_content'=>'fixture-key'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('panel_users', function ($t) {
            $t->id();
            $t->string('email');
            $t->boolean('banned');
        });
        $this->loginAsRole(1);
    }

    private function loginAsRole(int $role): void
    {
        Sanctum::actingAs((new User)->forceFill(['id'=>1, 'role'=>$role, 'email'=>'admin@example.test', 'password'=>'test-confirm']));
        $this->withToken('test-token');
    }

    private function fixture($model, array $fields): void
    {
        $table = $model->getTable();
        $row = $model->forceFill($fields)->getAttributes();
        if (!Schema::hasTable($table)) {
            Schema::create($table, function ($t) use ($row) {
                $t->id();
                foreach ($row as $key => $_) $t->text($key)->nullable();
            });
        }
        DB::table($table)->insert($row);
    }

    public function test_credentials_are_bound_to_administrator_session_and_expire(): void
    {
        $this->fixture(new ManagedServer, ['auth_type'=>'password','password'=>'sample-value','private_key'=>null,'private_key_passphrase'=>null]);
        $this->fixture(new ManagedServer, ['auth_type'=>'key','private_key'=>'sample-key','private_key_passphrase'=>'sample-phrase']);
        $this->assertStringNotContainsString('sample-value', ManagedServer::first()->toJson());
        $this->postJson(self::COPY)->assertStatus(423);
        $this->postJson(self::COPY, ['password'=>'incorrect'])->assertStatus(422);
        $reply = $this->postJson(self::COPY, ['password'=>'test-confirm'])->assertOk()->assertJsonPath('value', 'sample-value');
        $this->assertStringContainsString('no-store', $reply->headers->get('Cache-Control'));
        $grant = ['proof'=>$reply->json('proof')];
        $this->postJson(self::API.'copy/server/2/private_key', $grant)->assertOk()->assertJsonPath('value', 'sample-key');
        $this->postJson(self::API.'copy/server/2/private_key_passphrase', $grant)->assertOk()->assertJsonPath('value', 'sample-phrase');
        $this->postJson(self::API.'copy/server/2/password', $grant)->assertNotFound();
        $this->withToken('other')->postJson(self::COPY, $grant)->assertStatus(423);
        $this->travel(301)->seconds();
        $this->withToken('test-token')->postJson(self::COPY, $grant)->assertStatus(423);
        $this->loginAsRole(2);
        $this->postJson(self::COPY, ['password'=>'test-confirm'])->assertForbidden();
        $this->postJson(self::API.'certificate/node/1')->assertForbidden();
    }

    public function test_editor_reads_only_manual_pairs_including_dns_ingress_and_sealed_cdn(): void
    {
        $pair = ['mode'=>'content'] + self::PAIR;
        foreach ([new AnyConnectInstance, new IpsecInstance] as $model) {
            $this->fixture($model, ['certificate_config'=>$pair]);
        }
        $this->fixture(new SmartDnsInstance, ['certificate_config'=>$pair,'configuration'=>[],'ingress_instance_id'=>null]);
        $this->fixture(new SmartDnsInstance, ['configuration'=>['managed_tunnel'=>true],'ingress_instance_id'=>1]);
        $this->fixture(new ProxyServer, ['cert_config'=>['cert_mode'=>'content'] + self::PAIR]);
        $this->fixture(new ServerTunnel, ['settings'=>['cdn'=>['cert_config'=>[
            'cert_mode'=>'content', 'cert_content'=>self::PAIR['cert_content'],
            'sealed'=>Crypt::encryptString(json_encode(['key_content'=>self::PAIR['key_content']])),
        ]]]]);
        foreach (['node/1','smartdns/1','smartdns/2','anyconnect/1','ipsec/1','tunnel/1'] as $path) {
            $reply = $this->postJson(self::API.'certificate/'.$path)->assertOk();
            $reply->assertExactJson(['certificate'=>self::PAIR['cert_content'], 'key'=>self::PAIR['key_content']]);
            $this->assertStringContainsString('no-store', $reply->headers->get('Cache-Control'));
        }
        $this->fixture(new IpsecInstance, ['certificate_config'=>['mode'=>'http'] + self::PAIR]);
        $this->postJson(self::API.'certificate/ipsec/2')->assertNotFound();
    }

    public function test_node_lists_omit_keys_and_unchanged_edit_preserves_both_copies(): void
    {
        $pair = ['cert_mode'=>'content'] + self::PAIR;
        $pair['cert_content'] .= "\nfixture-key";
        $node = (new ProxyServer)->forceFill(['cert_config'=>$pair, 'protocol_settings'=>['cert_config'=>$pair]]);
        $data = NodeCertificateEditor::present($node);
        $this->assertStringNotContainsString('fixture-key', json_encode($data));
        $restored = NodeCertificateEditor::restore($data, $node);
        $this->assertSame($pair, $restored['cert_config']);
        $this->assertSame($pair, $restored['protocol_settings']['cert_config']);
    }

    public function test_cpu_count_uses_existing_sample(): void
    {
        $host = new class extends PanelHostResources {
            public int $reads = 0;
            protected function read(string $name): string|false
            {
                if ($name !== 'stat') return false;
                $this->reads++;
                return "cpu  1 2 3 4\ncpu0 0 1 1 2\ncpu1 1 1 2 2\n";
            }
        };
        $this->assertSame(2, $host->snapshot()['cores']);
        $this->assertSame(1, $host->reads);
    }
}
