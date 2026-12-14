<?php

namespace TinCat\HdrjpgSdkPhp;

use ZipArchive;
use TinCat\HdrjpgSdkPhp\Entity\Conversion;
use TinCat\HdrjpgSdkPhp\Provider\ApiProvider;
use TinCat\HdrjpgSdkPhp\Entity\ConversionFile;
use TinCat\HdrjpgSdkPhp\Service\ResponseBuilderFile;
use TinCat\HdrjpgSdkPhp\Exception\ApiClientException;
use TinCat\HdrjpgSdkPhp\Exception\ApiNotFoundException;
use TinCat\HdrjpgSdkPhp\Exception\ConversionFailedException;
use TinCat\HdrjpgSdkPhp\Service\ResponseBuilderSingleConversion;

class Client
{
    private ApiProvider $apiProvider;

    /**
     * @param string $apiKey The hdrjpg.com secret api key.
     * @param bool $hostIsHttps Whether the requests to the API should be done via HTTPs. By default all requests are done via HTTPs.
     * @param string $hostName The API's hostname if it's different than the default api.hdrjpg.com.
     * @param int $hostPort The API's port if it's different than the default 443.
     */
    function __construct(
        string $apiKey,
        bool $hostIsHttps = true,
        string $hostName = 'api.hdrjpg.com',
        int $hostPort = 443
    )
    {
        $this->apiProvider = new ApiProvider(
            $apiKey,
            $hostIsHttps,
            $hostName,
            $hostPort
        );
    }

    /**
     * Submits a file for conversion
     * @param string $filePath
     * @param array $variants
     * @return Conversion
     */
    function submit(
        string $filePath,
        array $variants = []
    ): Conversion
    {
        return
            $this->apiProvider->query(
                new ResponseBuilderSingleConversion,
                'convert',
                'POST',
                [
                    'variant' => json_encode($variants)
                ],
                [
                    'sourceImage' => $filePath
                ]
            );
    }

    /**
     * Deletes a conversion.
     * @param string $conversionUuid The conversion UUID
     * @return Conversion
     */
    function deleteConversion(
        string $conversionUuid
    ): Conversion
    {
        return
            $this->apiProvider->query(
                new ResponseBuilderSingleConversion,
                'delete',
                'DELETE',
                [
                    'conversionUuid' => $conversionUuid
                ],
            );
    }

    /**
     * Gets information about a conversion
     * @param string $conversionUuid The conversion UUID
     * @return Conversion
     */
    function getConversion(
        string $conversionUuid
    ): Conversion
    {
        return
            $this->apiProvider->query(
                new ResponseBuilderSingleConversion,
                'status',
                'GET',
                [
                    'conversionUuid' => $conversionUuid
                ],
            );
    }

    /**
     * Downloads a ZIP file that contains all the files resulting from a conversion
     * @param string $conversionUuid
     * @param string $destinationDirectory If not specified, the default system temp directory will be used.
     * @return string The complete downloaded file path
     */
    function downloadConversionResultZip(
        string $conversionUuid,
        string $destinationDirectory = ''
    ): string
    {
        return $this->downloadFile('download', $conversionUuid, $destinationDirectory);
    }

    /**
     * Downloads the conversion's source image as HDRJPG converted it, cleaned of its personal metadata (GPS, dates,
     * serial numbers, maker notes...), in its original format and with its HDR information intact.
     * Available when the conversion can be downloaded and its isSourceCleaned is true.
     * @param string $conversionUuid
     * @param string $destinationDirectory If not specified, the default system temp directory will be used.
     * @return string The complete downloaded file path
     * @throws ApiNotFoundException When the source could not be cleaned, or the conversion's files are not available
     */
    function downloadConversionSource(
        string $conversionUuid,
        string $destinationDirectory = ''
    ): string
    {
        return $this->downloadFile('download-source', $conversionUuid, $destinationDirectory);
    }

    /**
     * Downloads the file an endpoint answers with for a conversion, under the name the API gives it
     * @return string The complete downloaded file path
     */
    private function downloadFile(
        string $endpoint,
        string $conversionUuid,
        string $destinationDirectory
    ): string
    {
        if (!$destinationDirectory) {
            $destinationDirectory = sys_get_temp_dir();
        }

        $tempFilePath = sys_get_temp_dir().'/'.uniqid();

        try {
            $fileName =
                $this->apiProvider->query(
                    new ResponseBuilderFile,
                    $endpoint,
                    'GET',
                    [
                        'conversionUuid' => $conversionUuid
                    ],
                    [],
                    $tempFilePath
                );

            $finalFilePath = rtrim($destinationDirectory, '/').'/'.basename($fileName);
            if (!rename($tempFilePath, $finalFilePath)) {
                throw new ApiClientException('Could not store the downloaded file in '.$destinationDirectory);
            }
        } finally {
            // An error response is written to the file too
            if (is_file($tempFilePath)) {
                unlink($tempFilePath);
            }
        }

        return $finalFilePath;
    }

    /**
     * Downloads the files resulting from a conversion and stores them in the specified directory
     * @param string $conversionUuid
     * @param string $destinationDirectory If not specified, the default system temp directory will be used.
     * @return void
     */
    function downloadConversionResultFiles(
        string $conversionUuid,
        string $destinationDirectory = ''
    )
    {
        $fileName = $this->downloadConversionResultZip($conversionUuid);
        $zip = new ZipArchive;
        if ($zip->open($fileName) !== true) {
            throw new ApiClientException('Could not unzip the conversion result file');
        }
        $zip->extractTo($destinationDirectory);
        $zip->close();
        unlink($fileName);
    }

    /**
     * Submits a file for conversion
     * @param string $filePath
     * @param array $variants
     * @param string $destinationDirectory If not specified, the default system temp directory will be used.
     * @param callable $onProgress A function that will be called while the conversion is running each time the conversion state changes. The Conversion object will be passed to the function as the only parameter.
     * @param int $pollInterval The number of seconds to wait between calls to the API to obtain the status of the conversion.
     * @return Conversion
     */
    function convert(
        string $filePath,
        array $variants = [],
        string $destinationDirectory = '',
        ?callable $onProgress = null,
        int $pollInterval = 2
    ): Conversion
    {
        if ($pollInterval < 2) {
            throw new ApiClientException('Please do not poll faster than 2 seconds');
        }

        $conversion =
            $this->submit(
                $filePath,
                $variants
            );

        if ($onProgress) {
            $onProgress($conversion);
        }

        while (true) {

            $updatedConversion = $this->getConversion($conversion->uuid);

            if ($onProgress && $updatedConversion->isDifferentState($conversion)) {
                $onProgress($updatedConversion);
            }

            $conversion = $updatedConversion;

            if ($updatedConversion->isCanBeDownloaded()) {
                break;
            }

            if ($updatedConversion->status === Conversion::STATUS_CANCELLED) {
                throw new ConversionFailedException('Conversion was cancelled');
            }

            if ($updatedConversion->status === Conversion::STATUS_DELETED) {
                throw new ConversionFailedException('Conversion was deleted');
            }

            if ($updatedConversion->status === Conversion::STATUS_FAILED) {

                $failDescriptions = [];
                if ($updatedConversion->failDescriptions) {
                    $failDescriptions = array_merge($failDescriptions, $updatedConversion->failDescriptions);
                }

                if ($updatedConversion->variants) {
                    foreach ($updatedConversion->variants as $variantKey => $variant) {
                        if ($variant->failDescriptions) {
                            $failDescriptions = array_merge(
                                $failDescriptions,
                                array_map(
                                    fn ($failDescriptions) => 'Variant #'.$variantKey.': '.$failDescriptions.' ('.$variant->outputImageFileName.')',
                                    $variant->failDescriptions
                                )
                            );
                        }
                    }
                }

                throw new ConversionFailedException('Conversion failed'.($failDescriptions ? ' ('.implode(' / ', $failDescriptions).')' : null));
            }

            sleep($pollInterval);
        }

        $this->downloadConversionResultFiles($conversion->uuid, $destinationDirectory);

        return $conversion;
    }
}
