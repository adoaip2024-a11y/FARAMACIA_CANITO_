<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class CanitoPhase10HttpProbeTest extends TestCase
{
    /** @return array<string, mixed> */
    private function runPowerShell(string $script): array
    {
        $project = dirname(__DIR__, 2);
        $file = str_replace("'", "''", $project.'/database/canito_production_operations.ps1');
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__OPERATIONS__', $file, $script)], $project);
        $process->setTimeout(30)->mustRun();
        $this->assertStringNotContainsString('PRIVATE_BODY_CONTENT', $process->getOutput());
        $this->assertStringNotContainsString('PRIVATE_ERROR_CONTENT', $process->getOutput());

        return json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
    }

    public function test_transport_has_no_proxy_cookies_credentials_redirects_or_implicit_timeout(): void
    {
        $result = $this->runPowerShell(<<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__OPERATIONS__'
$transport=New-CanitoPhase10HttpTransport
try {
 [pscustomobject]@{Proxy=$transport.Handler.UseProxy;Redirects=$transport.Handler.AllowAutoRedirect;Cookies=$transport.Handler.UseCookies;Credentials=$transport.Handler.UseDefaultCredentials;TimeoutIsExplicit=($transport.Client.Timeout -eq [Threading.Timeout]::InfiniteTimeSpan)}|ConvertTo-Json -Compress
} finally {$transport.Client.Dispose()}
POWERSHELL);
        $this->assertFalse($result['Proxy']);
        $this->assertFalse($result['Redirects']);
        $this->assertFalse($result['Cookies']);
        $this->assertFalse($result['Credentials']);
        $this->assertTrue($result['TimeoutIsExplicit']);
    }

    #[TestWith(['maintenance', 'RESPONSE', 503, 'COMPLETE', true, 503])]
    #[TestWith(['open', 'RESPONSE', 200, 'COMPLETE', true, 200])]
    #[TestWith(['wrong_maintenance_header', 'RESPONSE', 503, 'COMPLETE', false, 503])]
    #[TestWith(['unexpected_maintenance_header', 'RESPONSE', 200, 'COMPLETE', false, 200])]
    #[TestWith(['redirect', 'RESPONSE', 302, 'COMPLETE', false, 200])]
    #[TestWith(['headers_timeout', 'TIMEOUT', null, 'HEADERS', false, 200])]
    #[TestWith(['deadline_timeout', 'TIMEOUT', null, 'HEADERS', false, 200])]
    #[TestWith(['body_timeout', 'TIMEOUT', 200, 'BODY', false, 200])]
    #[TestWith(['truncated_body', 'ERROR', 200, 'BODY', false, 200])]
    #[TestWith(['network_error', 'ERROR', null, 'HEADERS', false, 200])]
    public function test_probe_distinguishes_response_phases_and_never_accepts_partial_success(
        string $scenario, string $outcome, ?int $status, string $phase, bool $accepted, int $expectedStatus,
    ): void {
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__OPERATIONS__'
Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Net;
using System.Net.Http;
using System.Threading;
using System.Threading.Tasks;
public sealed class CanitoProbeThrowingContent : HttpContent {
    protected override bool TryComputeLength(out long length) { length=0; return false; }
    protected override Task SerializeToStreamAsync(Stream stream, TransportContext context) {
        return Task.FromException(new OperationCanceledException("PRIVATE_ERROR_CONTENT"));
    }
}
public sealed class CanitoProbeFakeHandler : HttpMessageHandler {
    public string Scenario;
    public int Requests;
    public string LastUri="";
    public string LastMethod="";
    public string LastHost="";
    public bool LastClose;
    public bool HadAuthorization;
    public bool HadCookie;
    protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken token) {
        Requests++;
        LastUri=request.RequestUri.AbsoluteUri;
        LastMethod=request.Method.Method;
        LastHost=request.Headers.Host;
        LastClose=request.Headers.ConnectionClose==true;
        HadAuthorization=request.Headers.Authorization!=null;
        HadCookie=request.Headers.Contains("Cookie");
        if(Scenario=="headers_timeout") {
            return Task.FromException<HttpResponseMessage>(new TaskCanceledException("PRIVATE_ERROR_CONTENT"));
        }
        if(Scenario=="deadline_timeout") {
            return Task.Delay(Timeout.Infinite,token).ContinueWith<HttpResponseMessage>(
                task => { throw new TaskCanceledException("PRIVATE_ERROR_CONTENT"); },
                CancellationToken.None,TaskContinuationOptions.ExecuteSynchronously,TaskScheduler.Default);
        }
        if(Scenario=="network_error") {
            return Task.FromException<HttpResponseMessage>(new HttpRequestException("PRIVATE_ERROR_CONTENT"));
        }
        var response=new HttpResponseMessage(HttpStatusCode.OK);
        response.Content=new StringContent("PRIVATE_BODY_CONTENT");
        if(Scenario=="maintenance" || Scenario=="wrong_maintenance_header") {
            response.StatusCode=HttpStatusCode.ServiceUnavailable;
            response.Headers.TryAddWithoutValidation("X-Canito-Maintenance",Scenario=="maintenance"?"farmacia":"other");
        }
        if(Scenario=="unexpected_maintenance_header") {
            response.Headers.TryAddWithoutValidation("X-Canito-Maintenance","farmacia");
        }
        if(Scenario=="redirect") {
            response.StatusCode=HttpStatusCode.Found;
            response.Headers.Location=new Uri("http://unapproved.invalid/");
        }
        if(Scenario=="body_timeout") { response.Content=new CanitoProbeThrowingContent(); }
        if(Scenario=="truncated_body") { response.Content.Headers.ContentLength=999; }
        return Task.FromResult(response);
    }
}
'@
$script:fixtureHandler=[CanitoProbeFakeHandler]::new()
$script:fixtureHandler.Scenario='__SCENARIO__'
function New-CanitoPhase10HttpTransport {
 $client=[Net.Http.HttpClient]::new($script:fixtureHandler)
 $client.Timeout=[Threading.Timeout]::InfiniteTimeSpan
 [pscustomobject]@{Client=$client;Handler=$script:fixtureHandler}
}
$probe=Invoke-CanitoPhase10HttpProbe -TimeoutSeconds __BUDGET__
$accepted=$false
try {Assert-CanitoPhase10HttpProbe -Probe $probe -ExpectedStatus __STATUS__; $accepted=$true} catch {}
[pscustomobject]@{Probe=$probe;Accepted=$accepted;Requests=$script:fixtureHandler.Requests;URI=$script:fixtureHandler.LastUri;Method=$script:fixtureHandler.LastMethod;Host=$script:fixtureHandler.LastHost;Close=$script:fixtureHandler.LastClose;Authorization=$script:fixtureHandler.HadAuthorization;Cookie=$script:fixtureHandler.HadCookie}|ConvertTo-Json -Depth 5 -Compress
POWERSHELL;
        $budget = $scenario === 'deadline_timeout' ? 1 : 15;
        $result = $this->runPowerShell(str_replace(['__SCENARIO__', '__STATUS__', '__BUDGET__'], [$scenario, (string) $expectedStatus, (string) $budget], $script));
        $this->assertSame($outcome, $result['Probe']['Outcome']);
        $this->assertSame($status, $result['Probe']['StatusCode']);
        $this->assertSame($phase, $result['Probe']['Phase']);
        $this->assertSame($accepted, $result['Accepted']);
        $this->assertSame(1, $result['Requests']);
        $this->assertSame('http://127.0.0.1/farmacia/public/login', $result['URI']);
        $this->assertSame('localhost', $result['Host']);
        $this->assertSame('GET', $result['Method']);
        $this->assertTrue($result['Close']);
        $this->assertFalse($result['Authorization']);
        $this->assertFalse($result['Cookie']);
        $this->assertSame(0, $result['Probe']['AutomaticRetries']);
        $this->assertSame($budget, $result['Probe']['TimeoutSeconds']);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $result['Probe']['RequestId']);
        if ($scenario === 'deadline_timeout') {
            $this->assertGreaterThanOrEqual(700, $result['Probe']['TotalMilliseconds']);
            $this->assertLessThan(10000, $result['Probe']['TotalMilliseconds']);
        }
    }

    #[TestWith(['complete', true])]
    #[TestWith(['missing_screen', false])]
    #[TestWith(['hash_changed', false])]
    #[TestWith(['password_not_verified', false])]
    public function test_visible_confirmation_requires_complete_verified_evidence(string $scenario, bool $accepted): void
    {
        $report = ['status' => 'PRODUCTION_HTTP_AUTH_AND_MODULES_OK', 'administrator_id' => 1,
            'current_password_verified' => true, 'password_hash_unchanged' => true, 'http_login' => 302,
            'http_logout' => 302, 'anonymous_dashboard' => 302, 'csrf_rejected' => 419,
            'database_account' => 'canito_app_farmacia@127.0.0.1',
            'screens' => array_fill_keys(['dashboard', 'catalogo/productos', 'catalogo/productos/nuevo', 'compras/proveedores',
                'compras/proveedores/nuevo', 'compras', 'compras/nueva', 'inventario', 'inventario/movimientos', 'ventas', 'ventas/nueva'], 200)];
        if ($scenario === 'missing_screen') {
            unset($report['screens']['ventas']);
        } elseif ($scenario === 'hash_changed') {
            $report['password_hash_unchanged'] = false;
        } elseif ($scenario === 'password_not_verified') {
            $report['current_password_verified'] = false;
        }
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__OPERATIONS__'
$report=ConvertFrom-Json @'
__REPORT__
'@
$accepted=$false;$message=''
try {$message=Get-CanitoPhase10CompletionMessage $report;$accepted=$true} catch {}
[pscustomobject]@{Accepted=$accepted;Message=$message}|ConvertTo-Json -Compress
POWERSHELL;
        $result = $this->runPowerShell(str_replace('__REPORT__', json_encode($report, JSON_THROW_ON_ERROR), $script));
        $this->assertSame($accepted, $result['Accepted']);
        if ($accepted) {
            $this->assertStringContainsString('11 pantallas correctos', $result['Message']);
            $this->assertStringContainsString('http://localhost/farmacia/public/login', $result['Message']);
        }
    }
}
