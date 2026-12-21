<?php
declare(strict_types=1);

namespace Flownative\Pixxio\Service;

/*
 * This file is part of the Flownative.Pixxio package.
 *
 * (c) Robert Lemke, Flownative GmbH - www.flownative.com
 * (c) pixx.io GmbH - pixx.io
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Flownative\Pixxio\Exception\AssetNotFoundException;
use Flownative\Pixxio\Exception\AuthenticationFailedException;
use Flownative\Pixxio\Exception\ConnectionException;
use Flownative\Pixxio\Exception\Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Neos\Media\Domain\Model\AssetSource\SupportsSortingInterface;

/**
 * Pixx.io API client
 */
final class PixxioClient
{
    private Client $guzzleClient;

    private string $apiEndpointUri;

    private array $apiClientOptions;

    private array $imageOptions;

    /**
     * @var array
     */
    private static array $fields = [
        'id', 'fileName', 'fileType', 'keywords', 'height', 'width', 'subject', 'description',
        'modifyDate', 'fileSize', 'previewFileURL', 'modifiedPreviewFileURLs', 'importantMetadata'
    ];

    public function __construct(string $apiEndpointUri, string $apiKey, array $apiClientOptions, array $imageOptions)
    {
        $this->apiEndpointUri = rtrim($apiEndpointUri, '/');
        $this->apiClientOptions = $apiClientOptions + [
                'base_uri' => $this->apiEndpointUri,
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey
                ]
            ];
        $this->guzzleClient = new Client($this->apiClientOptions);
        $this->configureImageOptionsWithFallback($imageOptions);
    }

    private function configureImageOptionsWithFallback(array $imageOptions): void
    {
        $imageOptionsPresets = [
            'thumbnailUri' =>
                [
                    'width' => 400,
                    'height' => 400,
                    'quality' => 90
                ],
            'previewUri' =>
                [
                    'width' => 1500,
                    'height' => 1500,
                    'quality' => 90
                ],
            'originalUri' =>
                [
                    'sizeMax' => 1920,
                    'quality' => 90
                ]
        ];
        foreach ($imageOptionsPresets as $imageOptionPresetKey => $imageOptionPresetConfiguration) {
            if (isset($imageOptions[$imageOptionPresetKey]) === false) {
                $this->imageOptions[] = $imageOptionPresetConfiguration;
                continue;
            }
            $imageOption = $imageOptions[$imageOptionPresetKey];
            if (isset($imageOption['crop'], $imageOption['height']) && $imageOption['crop'] === false) {
                unset($imageOption['height'], $imageOption['crop']);
            }
            $this->imageOptions[] = $imageOption;
        }
    }

    /**
     * @throws Exception
     * @throws \JsonException
     */
    public function getFile(string $id): object
    {
        $options = new \stdClass();
        $options->previewFileOptions = json_encode($this->imageOptions, JSON_THROW_ON_ERROR);
        $options->responseFields = json_encode(self::$fields, JSON_THROW_ON_ERROR);

        $uri = new Uri($this->apiEndpointUri . '/files/' . $id);
        $uri = $uri->withQuery(http_build_query($options));
        return $this->request('GET', $uri);
    }

    /**
     * @throws Exception
     */
    public function updateFile(string $id, array $metadata): object
    {
        if (!isset($metadata['keywords'])) {
            throw new Exception('updateFile: Only support for keywords is implemented yet', 1587559102);
        }

        $options = new \stdClass();
        $options->keywords = $metadata['keywords'];

        $uri = new Uri($this->apiEndpointUri . '/files/' . $id);
        try {
            return $this->guzzleClient->request(
                'PUT',
                $uri,
                [
                    'form_params' => [
                        'options' => json_encode($options, JSON_THROW_ON_ERROR)
                    ]
                ]
            );
        } catch (GuzzleException $exception) {
            throw new ConnectionException('Updating file failed: ' . $exception->getMessage(), 1587559150);
        }
    }

    /**
     * @throws AuthenticationFailedException
     * @throws ConnectionException
     * @throws \JsonException
     */
    public function search(string $queryExpression, string $formatType, array $fileTypes, int $directoryFilter = null, string $pageCursor = '', int $limit = 50, array $orderings = []): object
    {
        $options = new \stdClass();
        $options->pageSize = $limit;
        // Cursor-based pagination: the first page is requested without a cursor, subsequent
        // pages use the "cursor" value returned in the previous response. The deprecated
        // offset-based "page" parameter must not be used anymore (removed by pixx.io on 2026-06-10).
        if ($pageCursor !== '') {
            $options->pageCursor = $pageCursor;
        }
        $options->previewFileOptions = json_encode($this->imageOptions, JSON_THROW_ON_ERROR);
        $options->responseFields = json_encode(self::$fields, JSON_THROW_ON_ERROR);

        $filters = [];

        if ($directoryFilter !== null) {
            $filters[] = ['filterType' => 'directory', 'directoryID' => $directoryFilter, 'includeSubdirectories' =>  true];
        }
        if ($formatType !== '') {
            $filters[] = ['filterType' => 'fileType', 'fileType' => $formatType];
        }
        if ($fileTypes !== []) {
            foreach ($fileTypes as $fileType) {
                $filters[] = ['filterType' => 'fileExtension', 'fileExtension' => $fileType];
            }
        }

        if (!empty($queryExpression)) {
            $filters[] = [
                'filterType' => 'connectorOr',
                'filters' => [[
                    'filterType' => 'subject',
                    'term' => $queryExpression,
                    'exactMatch' => false,
                    'useSynonyms' => true,
                ], [
                    'filterType' => 'description',
                    'term' => $queryExpression,
                    'exactMatch' => false,
                    'useSynonyms' => true,
                ], [
                    'filterType' => 'keyword',
                    'term' => $queryExpression,
                    'exactMatch' => false,
                    'useSynonyms' => true,
                ], [
                    'filterType' => 'fileName',
                    'term' => $queryExpression,
                    'exactMatch' => false,
                    'useSynonyms' => true,
                ]]
            ];
        }

        if ($filters !== []) {
            if (count($filters) > 1) {
                $options->filter = json_encode([
                    'filterType' => 'connectorAnd',
                    'filters' => $filters
                ], JSON_THROW_ON_ERROR);
            } else {
                $options->filter = json_encode(current($filters), JSON_THROW_ON_ERROR);
            }
        }

        if (isset($orderings['resource.filename'])) {
            $options->sortBy = 'fileName';
            $options->sortDirection = ($orderings['resource.filename'] === SupportsSortingInterface::ORDER_DESCENDING) ? 'desc' : 'asc';
        }

        if (isset($orderings['lastModified'])) {
            $options->sortBy = 'uploadDate';
            $options->sortDirection = ($orderings['lastModified'] === SupportsSortingInterface::ORDER_DESCENDING) ? 'desc' : 'asc';
        }

        $uri = (new Uri($this->apiEndpointUri . '/files'))->withQuery(http_build_query($options));
        return $this->request('GET', $uri);
    }

    /**
     * @throws AuthenticationFailedException
     * @throws ConnectionException
     * @throws \JsonException
     */
    public function getDirectories(): array
    {
        $options = new \stdClass();
        $options->responseFields = json_encode(['id', 'name', 'parentID', 'path'], JSON_THROW_ON_ERROR);
        $options->pageSize = 20;
        $options->page = 1;

        $directories = [];
        do {
            $uri = (new Uri( $this->apiEndpointUri . '/directories'))->withQuery(http_build_query($options));
            $response = $this->request('GET', $uri);
            $directories[] = $response->directories;
            $options->page++;
        } while ($response->directories !== []);

        return array_merge(...$directories);
    }

    /**
     * @throws AssetNotFoundException
     * @throws ConnectionException
     * @throws AuthenticationFailedException
     * @throws \JsonException
     */
    private function request(string $method, Uri $uri): object
    {
        try {
            $response = $this->guzzleClient->request($method, $uri);
            $result = json_decode($response->getBody()->getContents(), false, 512, JSON_THROW_ON_ERROR);
            if ($result->success !== true) {
                if ($response->getStatusCode() === 401 || $response->getStatusCode() === 403) {
                    throw new AuthenticationFailedException($result->errorMessage, 1737726447);
                }
                throw new ConnectionException($result->errorMessage, 1737726800);
            }
            return $result;
        } catch (ClientException $exception) {
            if ($exception->getResponse()->getStatusCode() === 404) {
                throw new AssetNotFoundException('Request failed: ' . $exception->getMessage(), 1765728000, $exception);
            }
            throw new ConnectionException('Request failed: ' . $exception->getMessage(), 1737726691, $exception);
        } catch (GuzzleException $exception) {
            throw new ConnectionException('Request failed: ' . $exception->getMessage(), 1737726691, $exception);
        }
    }
}
