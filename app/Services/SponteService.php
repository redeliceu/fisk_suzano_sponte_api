<?php

namespace App\Services;

use App\Exceptions\SponteException;
use GuzzleHttp\Utils as GuzzleUtils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;
use Throwable;

/**
 * Cliente da API da Sponte (WSAPIEdu.asmx, HTTP GET).
 *
 * Regras para quem chama:
 *  - os métodos de lista devolvem sempre uma lista (0, 1 ou N itens), nunca um item solto;
 *  - qualquer falha (HTTP, conexão, XML inválido) vira SponteException, sem o sToken na mensagem.
 */
class SponteService
{
    /** Modos do eachAluno (ver lá). */
    public const ALUNOS_LIVE = 'live';

    public const ALUNOS_REFRESH = 'refresh';

    public const ALUNOS_REUSE = 'reuse';

    /** De onde veio a última lista do eachAluno: 'baixado' ou 'reaproveitado_<N>min'. */
    public ?string $alunosSource = null;

    protected string $apiUrl;

    protected ?string $token;

    protected ?string $codigoCliente;

    /** Handler Guzzle único por instância: reaproveita a conexão (keep-alive) entre chamadas. */
    protected $handler = null;

    public function __construct()
    {
        $this->apiUrl = rtrim((string) config('services.sponte.url'), '/');
        $this->token = config('services.sponte.token');
        $this->codigoCliente = config('services.sponte.codigo_cliente');
    }

    /**
     * Todos os alunos da unidade como lista (usado pela API /api/alunos).
     * Os commands usam eachAluno(), que não mantém a lista inteira em memória.
     */
    public function getAlunos(): array
    {
        return iterator_to_array($this->eachAluno(), false);
    }

    /**
     * Percorre os alunos um a um.
     *
     * A resposta do GetAlunos (~19 MB no sponte_api) vai para um arquivo e é lida em fluxo
     * com XMLReader: nem o XML nem a lista de alunos ficam inteiros na memória.
     * Erro de XML no meio do arquivo lança SponteException ao chegar nele.
     *
     * Modos (GetAlunos compartilhado entre os commands do mesmo ciclo):
     *  - ALUNOS_LIVE: baixa, lê e apaga (API /api/alunos);
     *  - ALUNOS_REFRESH: baixa e, se a leitura terminar sem erro, guarda o arquivo (student);
     *  - ALUNOS_REUSE: lê o arquivo guardado se tiver até SPONTE_ALUNOS_REUSE_MINUTES;
     *    senão baixa e guarda, como no REFRESH (enrollments, financial, installment).
     * Com SPONTE_ALUNOS_REUSE_MINUTES=0 os três modos se comportam como ALUNOS_LIVE.
     *
     * $this->alunosSource diz de onde veio a lista ('baixado' ou 'reaproveitado_<N>min').
     *
     * @return \Generator<int, array>
     */
    public function eachAluno(string $mode = self::ALUNOS_LIVE): \Generator
    {
        $cache = $this->alunosCachePath();
        $shared = $mode !== self::ALUNOS_LIVE && $cache !== null;

        if ($shared && $mode === self::ALUNOS_REUSE && ($age = $this->cacheAgeMinutes($cache)) !== null) {
            $this->alunosSource = "reaproveitado_{$age}min";

            yield from $this->readAlunos($cache);

            return;
        }

        if ($shared && ! is_dir(dirname($cache))) {
            @mkdir(dirname($cache), 0775, true);
        }

        // Mesmo diretório do arquivo guardado: o rename no fim é atômico.
        $path = tempnam($shared && is_dir(dirname($cache)) ? dirname($cache) : sys_get_temp_dir(), 'sponte-alunos-');
        $this->alunosSource = 'baixado';
        $complete = false;

        try {
            $this->get('GetAlunos', 'Nome=', alunos: true, sink: $path);

            yield from $this->readAlunos($path);

            $complete = true;
        } finally {
            // Só guarda um arquivo lido até o fim sem erro; quem estiver lendo o anterior
            // continua no arquivo antigo (no Linux o rename não afeta arquivos já abertos).
            if ($complete && $shared && @rename($path, $cache)) {
                @chmod($cache, 0664);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /** Caminho do GetAlunos guardado, ou null se o reaproveitamento estiver desligado. */
    protected function alunosCachePath(): ?string
    {
        $path = (string) config('services.sponte.alunos_reuse.path');

        return $this->reuseMinutes() > 0 && $path !== '' ? $path : null;
    }

    protected function reuseMinutes(): int
    {
        return max(0, (int) config('services.sponte.alunos_reuse.minutes', 0));
    }

    /** Idade em minutos do arquivo guardado, ou null se não existir, estiver vazio ou vencido. */
    protected function cacheAgeMinutes(string $path): ?int
    {
        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) === 0) {
            return null;
        }

        $age = intdiv(max(0, time() - (int) filemtime($path)), 60);

        return $age <= $this->reuseMinutes() ? $age : null;
    }

    /**
     * Lê um arquivo do GetAlunos em fluxo.
     *
     * @return \Generator<int, array>
     */
    protected function readAlunos(string $path): \Generator
    {
        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) === 0) {
            throw new SponteException('GetAlunos: resposta vazia da Sponte.');
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new \XMLReader;

        try {
            if (! $reader->open($path)) {
                throw new SponteException('GetAlunos: resposta não é um XML válido.');
            }

            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::ELEMENT && $reader->localName === 'wsAluno') {
                    $node = simplexml_load_string($reader->readOuterXml());

                    if ($node !== false) {
                        yield json_decode(json_encode($node), true) ?: [];
                    }
                }
            }

            $errors = libxml_get_errors();

            if ($errors !== []) {
                throw new SponteException('GetAlunos: XML inválido ('.trim($errors[0]->message).').');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Contas a receber (financeiro) do aluno. */
    public function getFinanceiro($studentId): array
    {
        return $this->getList('GetFinanceiro2', "AlunoID=$studentId", 'wsFinanceiro');
    }

    /** Parcelas do aluno, de todas as contas a receber. */
    public function getParcelas($studentId): array
    {
        return $this->getList('GetParcelas', "AlunoID=$studentId", 'wsParcela');
    }

    public function getParcelasPagar($studentId): array
    {
        return $this->getList('GetParcelasPagar', "AlunoID=$studentId", 'wsParcelaPagar');
    }

    /** Matrículas do aluno. */
    public function getMatriculas($studentId): array
    {
        return $this->getList('GetMatriculas', "AlunoID=$studentId", 'wsMatricula');
    }

    /** Resposta bruta do GetParcelas (usada só para inspeção). */
    public function getSituacoesAlunos($studentId): array
    {
        return $this->parseXml($this->get('GetParcelas', "AlunoID=$studentId"), 'GetParcelas');
    }

    /** Resposta bruta do GetParcelasPagar sem filtro (exposta em /api/contas/pagar). */
    public function getContasPagar(): array
    {
        return $this->parseXml($this->get('GetParcelasPagar'), 'GetParcelasPagar');
    }

    public function getLinhaDigitavelBoletos($accountReceivable, $numberInstallment)
    {
        $client = new \SoapClient("$this->apiUrl?wsdl", [
            'connection_timeout' => (int) config('services.sponte.http.connect_timeout', 10),
        ]);

        $params = [
            'nCodigoCliente' => $this->codigoCliente,
            'sToken' => $this->token,
            'nContaReceberID' => $accountReceivable,
            'nNumeroParcela' => $numberInstallment,
        ];

        $result = $client->__soapCall('GetLinhaDigitavelBoletos', [$params]);

        $xmlString = $result->GetLinhaDigitavelBoletosResult->any ?? null;

        if (! $xmlString || ! is_string($xmlString)) {
            return [
                'status' => 'error',
                'message' => 'Retorno inesperado da Sponte.',
                'linha_digitavel' => null,
            ];
        }

        // extrai só o trecho <diffgr:diffgram> ... </diffgr:diffgram>
        if (preg_match('/<diffgr:diffgram.*<\/diffgr:diffgram>/s', $xmlString, $matches)) {
            $xmlString = $matches[0];
        }

        $xml = $this->loadXml($xmlString, 'GetLinhaDigitavelBoletos');

        $retorno = $xml->DocumentElement->RetornosOperacao->RetornoOperacao ?? null;
        $linhaDigitavel = $xml->DocumentElement->RetornosOperacao->LinhaDigitavel ?? null;

        return [
            'status' => (string) $retorno,
            'linha_digitavel' => (string) $linhaDigitavel,
        ];
    }

    /**
     * Chama um método e devolve a lista de itens do elemento $key, normalizada:
     * nenhum item → [], um item → [item], vários → [item, ...].
     */
    protected function getList(string $method, ?string $search, string $key): array
    {
        $data = $this->parseXml($this->get($method, $search), $method);

        $items = $data[$key] ?? [];

        if (! is_array($items) || $items === []) {
            return [];
        }

        return array_is_list($items) ? $items : [$items];
    }

    /**
     * GET autenticado, com timeout, retry e falha tratada. Nunca devolve resposta com erro.
     */
    protected function get(string $method, ?string $search = null, bool $alunos = false, ?string $sink = null): Response
    {
        $query = [
            'nCodigoCliente' => $this->codigoCliente,
            'sToken' => $this->token,
        ];

        if ($search !== null) {
            $query['sParametrosBusca'] = $search;
        }

        try {
            $request = $this->request($alunos);

            if ($sink !== null) {
                // Corpo gravado direto em arquivo, sem passar pela memória.
                $request->sink($sink);
            }

            $response = $request->get("$this->apiUrl/$method", $query);
        } catch (ConnectionException $e) {
            throw new SponteException("$method: falha de conexão com a Sponte ({$this->sanitize($e->getMessage())}).");
        } catch (RequestException $e) {
            $response = $e->response;
        } catch (Throwable $e) {
            throw new SponteException("$method: erro inesperado (".class_basename($e).": {$this->sanitize($e->getMessage())}).");
        }

        if ($response->failed()) {
            $body = mb_substr($this->sanitize(trim(strip_tags($response->body()))), 0, 300);

            throw new SponteException("$method: HTTP {$response->status()} da Sponte. $body");
        }

        return $response;
    }

    protected function request(bool $alunos): PendingRequest
    {
        $retries = max(0, (int) config($alunos ? 'services.sponte.http.alunos_retries' : 'services.sponte.http.retries'));
        $delay = max(0, (int) config('services.sponte.http.retry_delay_ms', 1000));

        $request = Http::connectTimeout((int) config('services.sponte.http.connect_timeout', 10))
            ->timeout((int) config($alunos ? 'services.sponte.http.alunos_timeout' : 'services.sponte.http.timeout', 60))
            ->withHeaders(['Connection' => 'keep-alive'])
            ->setHandler($this->handler ??= GuzzleUtils::chooseHandler());

        if ($retries > 0) {
            // Backoff exponencial: delay, 2×delay, 4×delay...
            $delays = array_map(fn (int $i) => $delay * (2 ** $i), range(0, $retries - 1));

            $request->retry($delays, when: fn (Throwable $e) => $this->shouldRetry($e), throw: false);
        }

        return $request;
    }

    /** Repete só falhas transitórias: conexão/timeout, 429 e 5xx. */
    protected function shouldRetry(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    protected function parseXml(Response $response, string $method): array
    {
        $xml = $this->loadXml($response->body(), $method);

        return json_decode(json_encode($xml), true) ?: [];
    }

    protected function loadXml(string $body, string $method): SimpleXMLElement
    {
        if (trim($body) === '') {
            throw new SponteException("$method: resposta vazia da Sponte.");
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($body);

            if ($xml === false) {
                $error = libxml_get_errors()[0] ?? null;

                throw new SponteException("$method: XML inválido".($error ? ' ('.trim($error->message).')' : '').'.');
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Remove o sToken (e o código do cliente) de qualquer texto que vá para exceção ou log. */
    protected function sanitize(string $text): string
    {
        $text = preg_replace('/(sToken=)[^&\s"\']*/i', '$1***', $text) ?? $text;

        if (filled($this->token)) {
            $text = str_replace([$this->token, rawurlencode($this->token), urlencode($this->token)], '***', $text);
        }

        return $text;
    }
}
