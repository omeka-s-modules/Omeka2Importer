<?php

namespace Omeka2Importer\Job;

use Omeka\Job\AbstractJob;

class Import extends AbstractJob
{
    protected const DEFAULT_FILE_PAGE_LIMIT = 10000;

    protected $client;

    protected $endpoint;

    protected $api;

    protected $termIdMap;

    protected $collectionItemSetMap;

    protected $addedCount;

    protected $updatedCount;

    protected $typeMap;

    protected $templateMap;

    protected $elementMap;

    protected $htmlElementMap;

    protected $dctermsTitleId;

    protected $tagPropertyId;

    protected $logger;

    protected $importRecordId;

    public function perform()
    {
        $this->logger = $this->getServiceLocator()->get('Omeka\Logger');
        $this->collectionItemSetMap = [];
        if (is_array($this->getArg('type-class'))) {
            $this->typeMap = $this->getArg('type-class', []);
        } else {
            $this->typeMap = [];
        }
        if (is_array($this->getArg('type-template'))) {
            $this->templateMap = $this->getArg('type-template', []);
        } else {
            $this->templateMap = [];
        }

        if (is_array($this->getArg('element-property'))) {
            $this->elementMap = $this->getArg('element-property', []);
        } else {
            $this->elementMap = [];
        }

        $this->htmlElementMap = $this->getArg('html-element', []);

        $this->addedCount = 0;
        $this->updatedCount = 0;
        $this->endpoint = rtrim($this->getArg('endpoint'), '/'); //make this a filter? also, it's checked upon submission
        $this->client = $this->getServiceLocator()->get('Omeka2Importer\Omeka2Client');
        $this->client->setApiBaseUrl($this->endpoint);
        $this->client->setKey($this->getArg('key'));
        $this->api = $this->getServiceLocator()->get('Omeka\ApiManager');

        //cache the dcterms:title id for reuse during mapping in buildHtmlMediaJson
        $response = $this->api->search('properties', ['term' => 'dcterms:title']);
        if (!empty($response->getContent())) {
            $dctermsTitle = $response->getContent()[0];
            $this->dctermsTitleId = $dctermsTitle->id();
        }
        $this->tagPropertyId = $this->getArg('tagPropertyId');

        $comment = $this->getArg('comment');
        $Omeka2ImportJson = [
                            'o:job' => ['o:id' => $this->job->getId()],
                            'added_count' => 0,
                            'updated_count' => 0,
                            'comment' => $comment,
                          ];

        $response = $this->api->create('omekaimport_imports', $Omeka2ImportJson);
        $this->importRecordId = $response->getContent()->id();

        $options = $this->job->getArgs();
        if ($this->getArg('importCollections', false)) {
            $this->importCollections($options);
        }
        $this->importItems($options);
    }

    protected function importCollections($options = [])
    {
        if ($this->shouldStop()) {
            return;
        }

        $page = 1;

        if ($perPage = $this->getArg('perPage', false)) {
            $params = ['per_page' => $perPage];
        } else {
            $params = [];
        }

        $itemSetUpdateData = [];
        do {
            $params['page'] = $page;
            try {
                $clientResponse = $this->client->collections->get(null, $params);
            } catch (\Exception $e) {
                $this->logger->err((string) $e);
                continue;
            }
            if (!$clientResponse->isOK()) {
                $this->logger->err('HTTP problem: ' . $clientResponse->getStatusCode() . ' ' . $clientResponse->getReasonPhrase());
                continue;
            }
            $collectionsData = json_decode($clientResponse->getBody(), true);
            foreach ($collectionsData as $collectionData) {
                $omekaCollectionId = $collectionData['id'];
                $options['collectionId'] = $omekaCollectionId;

                $collectionImportRecord = $this->importRecord($omekaCollectionId, 'collection');

                $update = (bool) $this->getArg('update');
                if ($update && $collectionImportRecord) {
                    $itemSetJson = $this->buildResourceJson($collectionData, $options);
                    if ($itemSetJson === null || $this->shouldStop()) {
                        return;
                    }
                    $collectionImportRecordJson = ['o:job' => ['o:id' => $this->job->getId()],
                                                       ];

                    $updateImportRecordResponse = $this->api->update(
                                                    'omekaimport_records',
                                                    $collectionImportRecord->id(),
                                                    $collectionImportRecordJson);

                    $itemSet = $collectionImportRecord->itemSet();
                    if ($itemSet) {
                        $this->collectionItemSetMap[$omekaCollectionId] = $itemSet->id();
                        $this->api->update('item_sets', $itemSet->id(), $itemSetJson);
                    }
                } else {
                    $itemSetJson = $this->buildResourceJson($collectionData, $options);
                    if ($itemSetJson === null || $this->shouldStop()) {
                        return;
                    }
                    $response = $this->api->create('item_sets', $itemSetJson);
                    $itemSetReference = $response->getContent();
                    $itemSetId = $itemSetReference->id();
                    $collectionImportRecordJson = $this->buildImportRecordJson(
                                                     $omekaCollectionId,
                                                     $itemSetReference,
                                                     'collection'
                                               );
                    $response = $this->api->create('omekaimport_records', $collectionImportRecordJson);

                    $this->collectionItemSetMap[$omekaCollectionId] = $itemSetId;
                }
            }
            ++$page;
        } while ($this->hasNextPage($clientResponse) && !$this->shouldStop());
    }

    protected function importItems($options = [])
    {
        if ($this->shouldStop()) {
            return;
        }

        $em = $this->getServiceLocator()->get('Omeka\EntityManager');

        $page = 1;
        if ($perPage = $this->getArg('perPage', false)) {
            $params = ['per_page' => $perPage];
        } else {
            $params = [];
        }

        //if importing by collections from Omeka 2, the collection to use as
        //the param for querying the Omeka 2 API
        do {
            $params['page'] = $page;
            $this->logger->info("Importing item page $page");

            try {
                $clientResponse = $this->client->items->get(null, $params);
            } catch (\Exception $e) {
                $this->logger->err((string) $e);
                continue;
            }
            if (!$clientResponse->isOK()) {
                $this->logger->err('HTTP problem: ' . $clientResponse->getStatusCode() . ' ' . $clientResponse->getReasonPhrase());
                continue;
            }

            $itemsData = json_decode($clientResponse->getBody(), true);
            $toCreate = [];
            $toUpdate = [];
            foreach ($itemsData as $itemData) {
                if ($this->shouldStop()) {
                    return;
                }
                $itemJson = [];
                $itemJson = $this->buildResourceJson($itemData, $options);
                if ($itemJson === null || $this->shouldStop()) {
                    return;
                }

                //confusingly named, importRecord is the record of importing the item
                $importRecord = $this->importRecord($itemData['id']);
                //separate the items to create from those to update
                if ($importRecord) {
                    //add the Omeka S item id to the itemJson
                    //and key by the importRecordid for reuse
                    //in both updating the item itself, and the importRecord
                    $itemJson['id'] = $importRecord->item()->id();
                    $toUpdate[$importRecord->id()] = $itemJson;
                } else {
                    //key by the remote id for batchCreate
                    $toCreate[$itemData['id']] = $itemJson;
                }
            }

            if (count($toCreate) > 0) {
                $this->createItems($toCreate);
            }

            $update = (bool) $this->getArg('update');
            if ($update && count($toUpdate) > 0) {
                $this->updateItems($toUpdate);
            }

            ++$page;

            $comment = $this->getArg('comment');
            $Omeka2ImportJson = [
                                'o:job' => ['o:id' => $this->job->getId()],
                                'comment' => $comment,
                                'added_count' => $this->addedCount,
                                'updated_count' => $this->updatedCount,
                              ];

            $response = $this->api->update('omekaimport_imports', $this->importRecordId, $Omeka2ImportJson);
        } while ($this->hasNextPage($clientResponse) && !$this->shouldStop());
    }

    protected function createItems($toCreate)
    {
        $createResponse = $this->api->batchCreate('items', $toCreate, [], ['continueOnError' => true]);
        $createContent = $createResponse->getContent();
        $this->addedCount = $this->addedCount + count($createContent);
        $createImportRecordsJson = [];

        foreach ($createContent as $remoteId => $resourceReference) {
            $createImportRecordsJson[] = $this->buildImportRecordJson($remoteId, $resourceReference);
        }

        $createImportRecordResponse = $this->api->batchCreate('omekaimport_records', $createImportRecordsJson, [], ['continueOnError' => true]);
    }

    protected function updateItems($toUpdate)
    {
        $em = $this->getServiceLocator()->get('Omeka\EntityManager');
        //  batchUpdate would be nice, but complexities abound. See https://github.com/omeka/omeka-s/issues/326
        //only updating the job id for all
        $importRecordUpdateJson = ['o:job' => ['o:id' => $this->job->getId()]];
        foreach ($toUpdate as $importRecordId => $itemJson) {
            $this->updatedCount = $this->updatedCount + 1;
            $itemUpdateResponse = $this->api->update('items',
                                                     $itemJson['id'],
                                                     $itemJson,
                                                     [],
                                                     ['responseContent' => 'resource']);
            $importRecordResponse = $this->api->update('omekaimport_records',
                                                            $importRecordId,
                                                            $importRecordUpdateJson,
                                                            [],
                                                            ['responseContent' => 'resource']);
            $itemUpdateContent = $itemUpdateResponse->getContent();
            $importRecordContent = $importRecordResponse->getContent();
            $em->detach($itemUpdateContent);
            $em->detach($importRecordContent);
        }
    }

    protected function buildImportRecordJson($remoteId, $resourceReference, $type = 'item')
    {
        $recordJson = ['o:job' => ['o:id' => $this->job->getId()],
                            'endpoint' => $this->endpoint,
                            'remote_type' => $type,
                            'remote_id' => $remoteId,
                            ];
        if ($type == 'item') {
            $recordJson['o:item'] = ['o:id' => $resourceReference->id()];
        }

        if ($type == 'collection') {
            $recordJson['o:item_set'] = ['o:id' => $resourceReference->id()];
        }

        return $recordJson;
    }

    protected function buildResourceJson($importData, $options = [])
    {
        $config = $this->getServiceLocator()->get('Config');
        $importerClasses = $config['omeka2_importer_classes'] ?? [];
        $resourceJson = [];
        $resourceJson['remote_id'] = $importData['id'];
        $resourceJson['o:item_set'] = [];
        $resourceJson['o:is_public'] = $importData['public'];

        if (isset($importData['collection'])) {
            $omekaCollectionId = $importData['collection']['id'];
            if (isset($this->collectionItemSetMap[$omekaCollectionId])) {
                $resourceJson['o:item_set'][] = ['o:id' => $this->collectionItemSetMap[$omekaCollectionId]];
            }
        }

        if (isset($options['itemSet'])) {
            if (is_array($options['itemSet'])) {
                foreach ($options['itemSet'] as $itemSetId) {
                    $resourceJson['o:item_set'][] = ['o:id' => $itemSetId];
                }
            } else {
                $resourceJson['o:item_set'][] = ['o:id' => $options['itemSet']];
            }
        }

        $resourceClassId = null;
        $resourceTemplateId = null;
        if (isset($importData['item_type'])) {
            $itemTypeName = $importData['item_type']['name'];
            $itemTypeId = $importData['item_type']['id'];
            if (array_key_exists($itemTypeId, $this->typeMap)) {
                $resourceClassId = $this->typeMap[$itemTypeId];
            }
            if (array_key_exists($itemTypeId, $this->templateMap)) {
                $resourceTemplateId = $this->templateMap[$itemTypeId];
            }
        }
        $resourceJson['o:resource_class'] = ['o:id' => $resourceClassId];
        $resourceJson['o:resource_template'] = ['o:id' => $resourceTemplateId];
        $resourceJson = array_merge($resourceJson, $this->buildPropertyJson($importData));
        $mediaJson = $this->buildMediaJson($importData);
        if ($mediaJson === null) {
            return null;
        }
        $mediaJson = $this->buildHtmlMediaJson($importData, $mediaJson);
        $resourceJson = array_merge($resourceJson, $mediaJson);

        foreach ($importerClasses as $importerClass) {
            $importer = new $importerClass($this->client, $this->getServiceLocator());
            $resourceJson = $importer->import($importData, $resourceJson);
        }
        return $resourceJson;
    }

    protected function buildHtmlMediaJson($importData, $mediaJson)
    {
        // @TODO this imagines adding on to the o:media array.
        //probably rework these two methods to play better together
        //by generating the nested array for both, and tacking
        //on to o:media at a higher level
        $itemId = $importData['id'];
        foreach ($importData['element_texts'] as $elTextData) {
            if ($elTextData['html'] && array_key_exists($elTextData['element']['id'], $this->htmlElementMap)) {
                $htmlJson = [
                        'o:ingester' => 'html',
                        'o:source' => $elTextData['element']['name'],
                        'data' => [
                            'html' => $elTextData['text'],
                        ],
                ];
                $mediaJson['o:media'][] = $htmlJson;
            }
        }

        return $mediaJson;
    }

    protected function buildMediaJson($importData)
    {
        $itemId = $importData['id'];
        $mediaJson = ['o:media' => []];
        $seenIds = [];
        $params = ['item' => $itemId];
        if ($perPage = $this->getArg('perPage', false)) {
            $params['per_page'] = $perPage;
        }
        $pageLimit = $this->getArg('filePageLimit', self::DEFAULT_FILE_PAGE_LIMIT);
        if (is_string($pageLimit) && ctype_digit($pageLimit)) {
            $pageLimit = filter_var($pageLimit, FILTER_VALIDATE_INT);
        }
        if (!is_int($pageLimit) || $pageLimit < 1) {
            throw new \RuntimeException("Invalid file pagination limit for item $itemId.");
        }
        $requestedItemId = $this->normalizeClassicId($itemId);
        if ($requestedItemId === null) {
            throw new \RuntimeException("Invalid item ID $itemId for file pagination.");
        }

        // A server may enforce a smaller page size or omit pagination headers.
        // Only an empty page proves that all files have been retrieved.
        $advertisedTotal = null;
        for ($page = 1; $page <= $pageLimit; ++$page) {
            if ($this->shouldStop()) {
                return null;
            }
            $params['page'] = $page;
            try {
                $response = $this->client->files->get(null, $params);
            } catch (\Exception $e) {
                if ($this->shouldStop()) {
                    return null;
                }
                throw new \RuntimeException("Could not retrieve files for item $itemId, page $page.", 0, $e);
            }
            if ($this->shouldStop()) {
                return null;
            }
            if (!$response->isOK()) {
                throw new \RuntimeException("Could not retrieve files for item $itemId, page $page: HTTP " . $response->getStatusCode() . '.');
            }
            $totalHeader = $response->getHeaders()->get('Omeka-Total-Results');
            if ($totalHeader !== false && $totalHeader !== null) {
                $totalValue = $totalHeader->getFieldValue();
                if (is_string($totalValue)) {
                    $totalValue = trim($totalValue);
                }
                if (!(is_int($totalValue) && $totalValue >= 0)
                    && !(is_string($totalValue) && ctype_digit($totalValue)
                        && filter_var($totalValue, FILTER_VALIDATE_INT) !== false)
                ) {
                    throw new \RuntimeException("Invalid file pagination total for item $itemId, page $page.");
                }
                $advertisedTotal = max($advertisedTotal ?? 0, (int) $totalValue);
            }
            $body = $response->getBody();
            $filesData = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($filesData) || substr(ltrim($body), 0, 1) !== '[') {
                throw new \RuntimeException("Invalid files response for item $itemId, page $page.");
            }
            if (!$filesData) {
                $retrievedTotal = count($mediaJson['o:media']);
                if ($advertisedTotal !== null && $retrievedTotal < $advertisedTotal) {
                    throw new \RuntimeException(
                        "Incomplete files response for item $itemId: received $retrievedTotal of at least $advertisedTotal files."
                    );
                }
                return $mediaJson;
            }

            foreach ($filesData as $fileData) {
                if ($this->shouldStop()) {
                    return null;
                }
                if (!is_array($fileData) || !isset($fileData['id'])
                    || !isset($fileData['original_filename'], $fileData['file_urls']['original'], $fileData['element_texts'])
                    || !is_string($fileData['original_filename']) || !is_string($fileData['file_urls']['original'])
                    || !is_array($fileData['element_texts'])
                ) {
                    throw new \RuntimeException("Invalid file record for item $itemId, page $page.");
                }
                $fileId = $this->normalizeClassicId($fileData['id']);
                if ($fileId === null) {
                    throw new \RuntimeException("Invalid file record for item $itemId, page $page.");
                }
                if (isset($seenIds[$fileId])) {
                    throw new \RuntimeException("Invalid or duplicate file ID for item $itemId, page $page.");
                }
                $ownerId = isset($fileData['item']) && is_array($fileData['item']) && array_key_exists('id', $fileData['item'])
                    ? $this->normalizeClassicId($fileData['item']['id'])
                    : null;
                if ($ownerId === null || $ownerId !== $requestedItemId) {
                    throw new \RuntimeException("Invalid file ownership metadata for item $itemId, page $page.");
                }
                foreach ($fileData['element_texts'] as $elementText) {
                    if (!is_array($elementText) || !isset($elementText['text'], $elementText['element']['id'], $elementText['element_set']['id'])
                        || !is_string($elementText['text'])
                    ) {
                        throw new \RuntimeException("Invalid file metadata for item $itemId, page $page.");
                    }
                }
                $seenIds[$fileId] = true;
                $fileJson = [
                    'o:ingester' => 'url',
                    'o:source' => $fileData['original_filename'],
                    'ingest_url' => $fileData['file_urls']['original'],
                ];
                $fileJson = array_merge($fileJson, $this->buildPropertyJson($fileData));
                $mediaJson['o:media'][] = $fileJson;
            }
        }

        throw new \RuntimeException("File pagination limit of $pageLimit pages exceeded for item $itemId.");
    }

    protected function normalizeClassicId($id)
    {
        if (is_int($id) && $id > 0) {
            return (string) $id;
        }
        if (is_string($id) && ctype_digit($id)) {
            $normalizedId = ltrim($id, '0');
            return $normalizedId === '' ? null : $normalizedId;
        }
        return null;
    }

    protected function buildPropertyJson($importData)
    {
        $propertyJson = [];
        foreach ($importData['element_texts'] as $elTextData) {
            if (!isset($importData['item']) && $elTextData['html'] && array_key_exists($elTextData['element']['id'], $this->htmlElementMap)) {
                // Skip if this is an item, the text was marked as HTML, and the
                // property is in the HTML element map. The element text will be
                // saved as HTML media instead.
                continue;
            }
            $value = strip_tags($elTextData['text']);
            $elementSetId = $elTextData['element_set']['id'];
            $elementId = $elTextData['element']['id'];

            //elementMap has keys of the element id, and array of propertyIds it's mapped to
            if (array_key_exists($elementId, $this->elementMap)) {
                //loop through all the mappings for that element and build json
                foreach ($this->elementMap[$elementId] as $propertyId) {
                    $propertyJson[$propertyId][] = [
                            '@value' => $value,
                            'property_id' => $propertyId,
                            'type' => 'literal',
                            ];
                }
            }
        }

        if ($this->tagPropertyId && isset($importData['tags']) && is_array($importData['tags'])) {
            foreach ($importData['tags'] as $tagData) {
                $propertyJson[$this->tagPropertyId][] = [
                    '@value' => $tagData['name'],
                    'property_id' => $this->tagPropertyId,
                    'type' => 'literal',
                ];
            }
        }

        return $propertyJson;
    }

    protected function importRecord($remoteId, $remoteType = 'item')
    {
        //see if the item has already been imported
        $response = $this->api->search('omekaimport_records',
                                ['remote_id' => $remoteId,
                                      'remote_type' => $remoteType,
                                      'endpoint' => $this->endpoint,
                                       ]);
        $content = $response->getContent();
        if (empty($content)) {
            return false;
        }

        return $importedItem = $content[0];
    }

    protected function hasNextPage($response)
    {
        $headers = $response->getHeaders();
        $linksHeaders = $response->getHeaders()->get('Link')->toString();

        return strpos($linksHeaders, 'rel="next"');
    }
}
