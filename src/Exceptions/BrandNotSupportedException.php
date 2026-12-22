<?php

declare(strict_types=1);

namespace Bluehost\StripePaymentsAPI\Exceptions;

use Bluehost\StripePaymentsAPI\Abstracts\ExceptionAbstract;

/**
 * Raised when the brand set in the Config is not among the brands registered
 * on the middleware.
 */
final class BrandNotSupportedException extends ExceptionAbstract
{
    /**
     * @param string[] $supportedBrands
     */
    public function __construct(string $brand, array $supportedBrands = [])
    {
        parent::__construct(
            sprintf('The brand "%s" is not supported by the payments middleware.', $brand),
            0,
            'brand_not_supported',
            [
                'brand' => $brand,
                'supported_brands' => array_values($supportedBrands),
            ]
        );
    }

    public function getBrand(): string
    {
        return (string) ($this->details['brand'] ?? '');
    }

    /**
     * @return string[]
     */
    public function getSupportedBrands(): array
    {
        return $this->details['supported_brands'] ?? [];
    }
}
