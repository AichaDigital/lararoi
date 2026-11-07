<?php

namespace Aichadigital\Lararoi\Providers;

use Aichadigital\Lararoi\Contracts\VatProviderInterface;
use Aichadigital\Lararoi\Exceptions\ApiUnavailableException;
use Aichadigital\Lararoi\Support\LararoiConfig;
use Aichadigital\Lararoi\Support\VatFormat;
use Illuminate\Support\Facades\Log;
use SoapClient;
use SoapFault;

/**
 * Provider for VIES SOAP API (Official - Free)
 *
 * Official service from the European Commission
 */
class ViesSoapProvider implements VatProviderInterface
{
    protected bool $testMode;

    public function __construct(bool $testMode = false)
    {
        $this->testMode = $testMode;
    }

    public function verify(string $vatNumber, string $countryCode): array
    {
        $wsdl = $this->testMode
            ? 'https://ec.europa.eu/taxation_customs/vies/checkVatTestService.wsdl'
            : 'https://ec.europa.eu/taxation_customs/vies/checkVatService.wsdl';

        $timeout = LararoiConfig::timeout();

        try {
            $client = $this->makeClient($wsdl, [
                'soap_version' => SOAP_1_1,
                'exceptions' => true,
                'trace' => true,
                'cache_wsdl' => WSDL_CACHE_BOTH,
                'connection_timeout' => $timeout,
            ]);

            $result = $client->checkVat([
                'countryCode' => strtoupper($countryCode),
                'vatNumber' => $vatNumber,
            ]);

            return [
                'valid' => $result->valid ?? false,
                'name' => $result->name ?? null,
                'address' => $result->address ?? null,
                'request_date' => $result->requestDate ?? null,
                'vat_number' => $result->vatNumber ?? $vatNumber,
                'country_code' => $result->countryCode ?? strtoupper($countryCode),
                'api_source' => 'VIES_SOAP',
            ];
        } catch (SoapFault $e) {
            Log::warning('VIES SOAP error', [
                'country' => $countryCode,
                'vat' => VatFormat::mask($vatNumber),
                'fault_code' => $e->getCode(),
                'fault_string' => $e->getMessage(),
            ]);

            throw new ApiUnavailableException('VIES_SOAP', new \Exception($e->getMessage(), $e->getCode(), $e));
        } catch (\Exception $e) {
            Log::error('VIES SOAP unexpected error', [
                'country' => $countryCode,
                'vat' => VatFormat::mask($vatNumber),
                'error' => $e->getMessage(),
            ]);

            throw new ApiUnavailableException('VIES_SOAP', $e);
        }
    }

    /**
     * Instantiate the SOAP client. Extracted so tests can substitute a client
     * that raises SoapFault / errors, exercising the error-handling paths a
     * live SoapClient cannot cover deterministically without the network.
     *
     * @param  array<string, mixed>  $options
     */
    protected function makeClient(string $wsdl, array $options): SoapClient
    {
        return new SoapClient($wsdl, $options);
    }

    public function getName(): string
    {
        return 'VIES SOAP';
    }

    public function isAvailable(): bool
    {
        return extension_loaded('soap');
    }

    public function isFree(): bool
    {
        return true;
    }
}
