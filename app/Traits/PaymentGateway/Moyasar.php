<?php

namespace App\Traits\PaymentGateway;

use Exception;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use App\Models\TemporaryData;
use App\Http\Helpers\PaymentGateway;
use App\Constants\PaymentGatewayConst;

trait Moyasar
{
    private $moyasar_gateway_credentials;
    private $moyasar_request_credentials;

    public function moyasarInit($output = null)
    {
        if (!$output) {
            $output = $this->output;
        }

        $this->getMoyasarCredentials($output);
        $request_credentials = $this->getMoyasarRequestCredentials($output);

        return $this->moyasarCreateInvoice($request_credentials);
    }

    public function getMoyasarCredentials($output)
    {
        $gateway = $output['gateway'] ?? null;
        if (!$gateway) {
            throw new Exception("Payment gateway not available");
        }

        $test_secret_key_sample = ['test secret', 'test secret key', 'test api key', 'sandbox secret', 'sandbox key', 'test key', 'moyasar test secret key'];
        $live_secret_key_sample = ['live secret', 'live secret key', 'live api key', 'production secret', 'production key', 'live key', 'moyasar live secret key'];
        $base_url_sample = ['base url', 'api base url', 'endpoint', 'moyasar api url'];

        $test_secret_key = PaymentGateway::getValueFromGatewayCredentials($gateway, $test_secret_key_sample);
        $live_secret_key = PaymentGateway::getValueFromGatewayCredentials($gateway, $live_secret_key_sample);
        $base_url = PaymentGateway::getValueFromGatewayCredentials($gateway, $base_url_sample) ?: 'https://api.moyasar.com/v1';

        $mode = $gateway->env;
        $gateway_register_mode = [
            PaymentGatewayConst::ENV_SANDBOX => PaymentGatewayConst::ENV_SANDBOX,
            PaymentGatewayConst::ENV_PRODUCTION => PaymentGatewayConst::ENV_PRODUCTION,
        ];

        if (array_key_exists($mode, $gateway_register_mode)) {
            $mode = $gateway_register_mode[$mode];
        } else {
            $mode = PaymentGatewayConst::ENV_SANDBOX;
        }

        $credentials = (object)[
            'test_secret_key' => $test_secret_key,
            'live_secret_key' => $live_secret_key,
            'base_url' => $base_url,
            'mode' => $mode,
        ];

        $this->moyasar_gateway_credentials = $credentials;

        return $credentials;
    }

    public function getMoyasarRequestCredentials($output = null)
    {
        if (!$this->moyasar_gateway_credentials) {
            $this->getMoyasarCredentials($output);
        }

        if (!$output) {
            $output = $this->output;
        }

        $credentials = $this->moyasar_gateway_credentials;

        $request_credentials = [
            'base_url' => $credentials->base_url,
            'secret_key' => $output['gateway']->env == PaymentGatewayConst::ENV_PRODUCTION ? $credentials->live_secret_key : $credentials->test_secret_key,
        ];

        $this->moyasar_request_credentials = (object)$request_credentials;

        return (object)$request_credentials;
    }

    public function registerMoyasarEndpoints()
    {
        return [
            'invoices' => 'invoices',
            'invoice' => 'invoices/{id}',
        ];
    }

    public function getMoyasarEndpoint($name)
    {
        $endpoints = $this->registerMoyasarEndpoints();
        if (array_key_exists($name, $endpoints)) {
            return $endpoints[$name];
        }

        throw new Exception("Oops! Request endpoint not registered!");
    }

    private function moyasarAmountInMinorUnits(float $amount): int
    {
        return (int) round($amount * 100);
    }

    public function moyasarCreateInvoice($credentials)
    {
        $temp_record_token = generate_unique_string('temporary_datas', 'identifier', 60);
        $this->setUrlParams("token=" . $temp_record_token);

        $redirection = $this->getRedirection();
        $url_parameter = $this->getUrlParams();

        $endpoint = $credentials->base_url . "/" . $this->getMoyasarEndpoint('invoices');

        $payload = [
            'amount' => $this->moyasarAmountInMinorUnits($this->output['amount']->total_amount),
            'currency' => $this->output['currency']->currency_code,
            'description' => "Payment",
            'success_url' => $this->setGatewayRoute($redirection['return_url'], PaymentGatewayConst::MOYASAR, $url_parameter),
            'callback_url' => $this->setGatewayRoute($redirection['callback_url'], PaymentGatewayConst::MOYASAR, $url_parameter),
            'metadata' => [
                'token' => $temp_record_token,
            ],
        ];

        $response = Http::withBasicAuth($credentials->secret_key, '')
            ->acceptJson()
            ->post($endpoint, $payload);

        if ($response->failed()) {
            $error_response = $response->json();
            $message = $error_response['message'] ?? __('Unable to create Moyasar invoice.');
            throw new Exception(is_string($message) ? $message : __('Unable to create Moyasar invoice.'));
        }

        $response_array = $response->json();
        $invoice_url = $response_array['url'] ?? $response_array['invoice_url'] ?? null;

        if (!$invoice_url) {
            throw new Exception(__('Something went wrong! Please try again'));
        }

        $this->moyasarJunkInsert($this->output, $response_array, $temp_record_token);

        if (request()->expectsJson()) {
            $this->output['redirection_response'] = $response_array;
            $this->output['redirect_links'] = [];
            $this->output['redirect_url'] = $invoice_url;
            return $this->get();
        }

        return redirect()->away($invoice_url);
    }

    public function moyasarJunkInsert($output, $response, $identifier_token)
    {
        $data = [
            'gateway' => $output['gateway']->id,
            'currency' => $output['currency']->id,
            'amount' => json_decode(json_encode($output['amount']), true),
            'response' => $response,
            'creator_table' => auth()->guard(get_auth_guard())->user()->getTable(),
            'creator_id' => auth()->guard(get_auth_guard())->user()->id,
            'creator_guard' => get_auth_guard(),
            'booking_token' => $output['form_data']['token'] ?? null,
        ];

        return TemporaryData::create([
            'type' => PaymentGatewayConst::TYPEADDMONEY,
            'identifier' => $identifier_token,
            'data' => $data,
        ]);
    }

    public function moyasarSuccess($output)
    {
        $invoice = $this->fetchMoyasarInvoice($output);

        if (($invoice['status'] ?? null) !== 'paid') {
            throw new Exception(__('Payment not completed.'));
        }

        $output['capture'] = $invoice;

        try {
            $this->createTransaction($output);
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    public function moyasarCallbackResponse($callback_data, $output)
    {
        $invoice_id = $callback_data['data']['id']
            ?? $callback_data['id']
            ?? $callback_data['data']['invoice']['id']
            ?? null;

        if (!$invoice_id) {
            return;
        }

        $invoice = $this->fetchMoyasarInvoiceById($output, $invoice_id);

        if (($invoice['status'] ?? null) !== 'paid') {
            return;
        }

        $output['capture'] = $invoice;
        $this->createTransaction($output);
    }

    private function fetchMoyasarInvoice($output): array
    {
        $invoice_id = $output['tempData']['data']->response['id'] ?? null;
        if (!$invoice_id) {
            return $output['tempData']['data']->response ?? [];
        }

        return $this->fetchMoyasarInvoiceById($output, $invoice_id);
    }

    private function fetchMoyasarInvoiceById($output, string $invoice_id): array
    {
        $credentials = $this->getMoyasarRequestCredentials($output);
        $endpoint = $credentials->base_url . "/" . str_replace('{id}', $invoice_id, $this->getMoyasarEndpoint('invoice'));

        $response = Http::withBasicAuth($credentials->secret_key, '')
            ->acceptJson()
            ->get($endpoint);

        if ($response->failed()) {
            return $output['tempData']['data']->response ?? [];
        }

        return $response->json();
    }

    public function isMoyasar($gateway)
    {
        $search_keyword = ['moyasar', 'moyasar gateway', 'moyasar payment', 'gateway moyasar'];
        $gateway_name = $gateway->name;

        $search_text = Str::lower($gateway_name);
        $search_text = preg_replace("/[^A-Za-z0-9]/", "", $search_text);
        foreach ($search_keyword as $keyword) {
            $keyword = Str::lower($keyword);
            $keyword = preg_replace("/[^A-Za-z0-9]/", "", $keyword);
            if ($keyword == $search_text) {
                return true;
                break;
            }
        }
        return false;
    }
}
