<?php

/**
 * Nextcloud - google
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Julien Veyssier
 * @copyright Julien Veyssier 2020
 */

namespace OCA\Google\Service;

use DateTime;
use Ds\Set;
use Exception;
use Generator;
/** @psalm-suppress UndefinedClass */
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Google\AppInfo\Application;
use OCA\Google\BackgroundJob\ImportContactsJob;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Contacts\IManager as IContactManager;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCard;
use Throwable;

require_once __DIR__ . '/../../vendor/autoload.php';

/**
 * Service to make requests to Google v3 (JSON) API
 */
/** @psalm-suppress UndefinedClass */
class GoogleContactsAPIService {

	/**
	 * Card URI prefix used for cards created by this app so they can be
	 * distinguished from other cards in the address book (e.g. for deletion).
	 */
	private const GOOGLE_CARD_URI_PREFIX = 'google_contact_';

	public function __construct(
		protected string $appName,
		private LoggerInterface $logger,
		private IContactManager $contactsManager,
		/** @psalm-suppress PropertyNotSetInConstructor */
		private CardDavBackend $cdBackend,
		private GoogleAPIService $googleApiService,
		private IUserConfig $userConfig,
		private IJobList $jobList,
		private UserScopeService $userScopeService,
	) {
	}

	/**
	 * Get groups that are not empty and with type USER_CONTACT_GROUP
	 *
	 * @param string $userId
	 * @return array
	 */
	public function getContactGroupsById(string $userId): array {
		$groups = [];
		$params = [
			'pageSize' => 100,
		];
		do {
			$result = $this->googleApiService->request($userId, 'v1/contactGroups', $params, 'GET', 'https://people.googleapis.com/');
			if (isset($result['error'])) {
				return $result;
			}
			if (isset($result['contactGroups']) && is_array($result['contactGroups'])) {
				foreach ($result['contactGroups'] as $group) {
					$groupType = $group['groupType'] ?? '';
					$memberCount = $group['memberCount'] ?? 0;
					if ($groupType === 'USER_CONTACT_GROUP' && $memberCount > 0) {
						$groupResourceName = $group['resourceName'];
						$groups[$groupResourceName] = $group;
					}
				}
			}
			$params['pageToken'] = $result['nextPageToken'] ?? '';
		} while (isset($result['nextPageToken']));
		return $groups;
	}

	/**
	 * @param string $userId
	 * @return array
	 */
	public function getContactNumber(string $userId): array {
		$params = [
			'personFields' => implode(',', [
				'names',
			]),
		];
		$result = [];
		$contacts = $this->googleApiService->request($userId, 'v1/people/me/connections', $params, 'GET', 'https://people.googleapis.com/');
		if (isset($contacts['error'])) {
			return $contacts;
		}
		$result['nbContacts'] = $contacts['totalItems'] ?? 0;
		$scopes = $this->userConfig->getValueString($userId, Application::APP_ID, 'user_scopes', '{}', lazy: true);
		$scopes = json_decode($scopes, true);
		if (isset($scopes['can_access_other_contacts']) && $scopes['can_access_other_contacts'] === 1) {
			$params = [
				'readMask' => implode(',', [
					'names',
					'emailAddresses',
				]),
			];
			$otherContacts = $this->googleApiService->request($userId, 'v1/otherContacts', $params, 'GET', 'https://people.googleapis.com/');
			if (isset($otherContacts['error'])) {
				return $otherContacts;
			}
			$result['nbOtherContacts'] = $otherContacts['totalSize'] ?? 0;
		}
		return $result;
	}

	/**
	 * @param string $userId
	 * @param bool $otherContacts
	 * @return Generator
	 */
	public function getContactList(string $userId, bool $otherContacts = false): Generator {
		$params = [
			'personFields' => implode(',', [
				'addresses',
				'biographies',
				'birthdays',
				'emailAddresses',
				'genders',
				'memberships',
				'metadata',
				'names',
				'nicknames',
				'organizations',
				'phoneNumbers',
				'photos',
				'relations',
				'residences',
				'urls',
			]),
			'pageSize' => 100,
		];
		do {
			$result = $this->googleApiService->request($userId, 'v1/people/me/connections', $params, 'GET', 'https://people.googleapis.com/');
			if (isset($result['error'])) {
				return $result;
			}
			if (isset($result['connections']) && is_array($result['connections'])) {
				foreach ($result['connections'] as $contact) {
					yield $contact;
				}
			}
			$params['pageToken'] = $result['nextPageToken'] ?? '';
		} while (isset($result['nextPageToken']));
		if ($otherContacts) {
			$params = [
				'readMask' => implode(',', [
					'emailAddresses',
					'metadata',
					'names',
					'phoneNumbers',
					'photos',
				]),
				'sources' => 'READ_SOURCE_TYPE_CONTACT',
				'pageSize' => 100,
			];
			do {
				$result = $this->googleApiService->request($userId, 'v1/otherContacts', $params, 'GET', 'https://people.googleapis.com/');
				if (isset($result['error'])) {
					return $result;
				}
				if (isset($result['otherContacts']) && is_array($result['otherContacts'])) {
					foreach ($result['otherContacts'] as $contact) {
						yield $contact;
					}
				}
				$params['pageToken'] = $result['nextPageToken'] ?? '';
			} while (isset($result['nextPageToken']));
		}
		return [];
	}

	/**
	 * Resolve the address book the import should target, creating it if
	 * requested.
	 *
	 * @param string $userId
	 * @param ?string $uri
	 * @param int $key
	 * @param ?string $newAddrBookName
	 * @return array{key: int, uri: string, name: string, exists: bool}|array{error: string}
	 */
	private function getOrCreateAddressBook(string $userId, ?string $uri, int $key, ?string $newAddrBookName): array {
		if ($newAddrBookName === null || $newAddrBookName === '') {
			$newAddrBookName = 'Google Contacts import';
		}
		$addressBooks = $this->contactsManager->getUserAddressBooks();
		if ($key === 0) {
			foreach ($addressBooks as $ab) {
				if ($ab->getDisplayName() === $newAddrBookName) {
					return [
						'key' => intval($ab->getKey()),
						'uri' => $ab->getUri(),
						'name' => $ab->getDisplayName(),
						'exists' => true,
					];
				}
			}
			$key = $this->cdBackend->createAddressBook('principals/users/' . $userId, $newAddrBookName, []);
			return [
				'key' => $key,
				'uri' => $newAddrBookName,
				'name' => $newAddrBookName,
				'exists' => false,
			];
		}
		// existing address book, check if it exists
		foreach ($addressBooks as $ab) {
			if ($ab->getUri() === $uri && intval($ab->getKey()) === $key) {
				return [
					'key' => $key,
					'uri' => $ab->getUri(),
					'name' => $ab->getDisplayName(),
					'exists' => true,
				];
			}
		}
		return ['error' => 'no such address book'];
	}

	/**
	 * @param string $userId
	 * @param ?string $uri
	 * @param int $key
	 * @param ?string $newAddrBookName
	 * @return array
	 */
	public function importContacts(string $userId, ?string $uri, int $key, ?string $newAddrBookName, bool $deleteRemoved = false): array {
		$addressBook = $this->getOrCreateAddressBook($userId, $uri, $key, $newAddrBookName);

		if (isset($addressBook['error'])) {
			return [ 'error' => $addressBook['error'] ];
		}

		$key = $addressBook['key'];
		$hasExistingAddressBook = $addressBook['exists'];
		$otherContacts = $this->userConfig->getValueString($userId, Application::APP_ID, 'consider_other_contacts', '0', lazy: true) === '1';

		/** @var Set<string> $unseenURIs */
		$unseenURIs = new Set();
		if ($deleteRemoved) {
			foreach ($this->cdBackend->getCards($key) as $card) {
				$cardUri = $card['uri'] ?? '';
				if (str_starts_with($cardUri, self::GOOGLE_CARD_URI_PREFIX)) {
					$unseenURIs->add($cardUri);
				}
			}
		}

		$groupsById = $this->getContactGroupsById($userId);
		$contacts = $this->getContactList($userId, $otherContacts);
		$nbAdded = 0;
		$nbUpdated = 0;
		$nbDeleted = 0;
		$totalContactNumber = 0;

		foreach ($contacts as $c) {
			$totalContactNumber++;

			$googleResourceName = $c['resourceName'] ?? null;
			if ($googleResourceName === null) {
				$this->logger->debug('Skipping contact with no resourceName', ['contact' => $c, 'app' => Application::APP_ID]);
				continue;
			}
			// contacts are not displayed in the Contacts app if there are slashes in their URI...
			$googleResourceName = str_replace('/', '_', $googleResourceName);
			// Our own URI scheme so we know which cards belong to this app
			$objectUri = self::GOOGLE_CARD_URI_PREFIX . $googleResourceName;
			// This contact still exists in Google, keep its card around
			$unseenURIs->remove($objectUri);

			// check if contact exists and needs to be updated
			$existingContact = null;
			if ($hasExistingAddressBook) {
				$existingContact = $this->cdBackend->getCard($key, $objectUri);
				// migrate cards created under the legacy people_* scheme
				if (!$existingContact) {
					$existingContact = $this->cdBackend->getCard($key, $googleResourceName);
				}
				if ($existingContact) {
					$googleUpdateTime = $c['metadata']['sources'][0]['updateTime'] ?? null;
					if ($googleUpdateTime === null) {
						$googleUpdateTimestamp = 0;
					} else {
						try {
							$googleUpdateTimestamp = (new DateTime($googleUpdateTime))->getTimestamp();
						} catch (Exception|Throwable $e) {
							$googleUpdateTimestamp = 0;
						}
					}

					if ($googleUpdateTimestamp <= $existingContact['lastmodified']) {
						$this->logger->debug('Skipping existing contact which is up-to-date', ['contact' => $c, 'app' => Application::APP_ID]);
						continue;
					}
				}
			}

			$vCard = new VCard();

			$displayName = '';
			// we just take first name
			if (isset($c['names']) && is_array($c['names'])) {
				/** @var array{displayName?: string, familyName?: string, givenName?: string, middleName?: string, honorificPrefix?: string, honorificSuffix?: string } $n */
				foreach ($c['names'] as $n) {
					$displayName = $n['displayName'] ?? '';
					$familyName = $n['familyName'] ?? '';
					$firstName = $n['givenName'] ?? '';
					$additionalName = $n['middleName'] ?? '';
					$prefix = $n['honorificPrefix'] ?? '';
					$suffix = $n['honorificSuffix'] ?? '';
					if ($familyName || $firstName || $additionalName || $prefix || $suffix) {
						$prop = $vCard->createProperty('N', [0 => $familyName, 1 => $firstName, 2 => $additionalName, 3 => $prefix, 4 => $suffix]);
						$vCard->add($prop);
					}
					break;
				}
			}
			if ($displayName) {
				$prop = $vCard->createProperty('FN', $displayName);
				$vCard->add($prop);
			}

			// notes
			if (isset($c['biographies']) && is_array($c['biographies'])) {
				foreach ($c['biographies'] as $biography) {
					if (isset($biography['value'], $biography['contentType']) && $biography['contentType'] === 'TEXT_PLAIN') {
						$prop = $vCard->createProperty('NOTE', $biography['value']);
						$vCard->add($prop);
					}
				}
			}

			// websites
			if (isset($c['urls']) && is_array($c['urls'])) {
				foreach ($c['urls'] as $url) {
					if (isset($url['value'])) {
						$params = [
							'value' => 'uri',
						];
						if (isset($url['formattedType']) || isset($url['type'])) {
							$params['type'] = $url['formattedType'] ?? $url['type'];
						}
						$prop = $vCard->createProperty('URL', $url['value'], $params);
						$vCard->add($prop);
					}
				}
			}

			// group/label
			if (isset($c['memberships']) && is_array($c['memberships'])) {
				$contactGroupNames = [];
				/** @var array{contactGroupMembership: array{contactGroupResourceName: mixed}} $membership */
				foreach ($c['memberships'] as $membership) {
					if (isset(
						$membership['contactGroupMembership'],
						$membership['contactGroupMembership']['contactGroupResourceName'],
						$groupsById[$membership['contactGroupMembership']['contactGroupResourceName']]
					)) {
						$group = $groupsById[$membership['contactGroupMembership']['contactGroupResourceName']];
						$groupName = $group['formattedName'];
						$contactGroupNames[] = $groupName;
					}
				}
				if (!empty($contactGroupNames)) {
					$prop = $vCard->createProperty('CATEGORIES', $contactGroupNames);
					$vCard->add($prop);
				}
			}

			// photo
			if (isset($c['photos']) && is_array($c['photos'])) {
				foreach ($c['photos'] as $photo) {
					if (isset($photo['url'])) {
						// determine photo type
						$type = 'JPEG';
						if (preg_match('/\.jpg$/i', $photo['url']) || preg_match('/\.jpeg$/i', $photo['url'])) {
							$type = 'JPEG';
						} elseif (preg_match('/\.png$/i', $photo['url'])) {
							$type = 'PNG';
						}
						$photoFile = $this->googleApiService->simpleRequest($userId, $photo['url']);
						if (!isset($photoFile['error'])) {
							// try again to determine photo type from response headers
							if (isset($photoFile['headers'], $photoFile['headers']['Content-Type'])) {
								if (is_array($photoFile['headers']['Content-Type']) && count($photoFile['headers']['Content-Type']) > 0) {
									$contentType = $photoFile['headers']['Content-Type'][0];
								} else {
									$contentType = $photoFile['headers']['Content-Type'];
								}
								if ($contentType === 'image/png') {
									$type = 'PNG';
								} elseif ($contentType === 'image/jpeg') {
									$type = 'JPEG';
								}
							}

							$b64Photo = stripslashes('data:image/' . strtolower($type) . ';base64\,') . base64_encode($photoFile['body']);
							try {
								$prop = $vCard->createProperty(
									'PHOTO',
									$b64Photo,
									[
										'type' => $type,
										// 'encoding' => 'b',
									]
								);
								$vCard->add($prop);
							} catch (Exception|Throwable $ex) {
								$this->logger->warning('Error when setting contact photo "' . '<redacted>' . '" ' . $ex->getMessage(), ['app' => Application::APP_ID]);
							}
							break;
						}
					}
				}
			}

			// address
			if (isset($c['addresses']) && is_array($c['addresses'])) {
				/** @var array{streetAddress?: string, extendedAddress?: string, postalCode?: string, city?: string, region?: string, type?: string, country?: string, poBox?: string} $address */
				foreach ($c['addresses'] as $address) {
					$streetAddress = $address['streetAddress'] ?? '';
					$extendedAddress = $address['extendedAddress'] ?? '';
					$postalCode = $address['postalCode'] ?? '';
					$city = $address['city'] ?? '';
					$region = $address['region'] ?? '';
					$addrType = $address['type'] ?? '';
					$country = $address['country'] ?? '';
					$postOfficeBox = $address['poBox'] ?? '';

					$type = $addrType ? ['TYPE' => strtoupper($addrType)] : null;
					$addrProp = $vCard->createProperty('ADR',
						[0 => $postOfficeBox, 1 => $extendedAddress, 2 => $streetAddress, 3 => $city, 4 => $region, 5 => $postalCode, 6 => $country],
						$type
					);
					$vCard->add($addrProp);
				}
			}

			// birthday
			if (isset($c['birthdays']) && is_array($c['birthdays'])) {
				foreach ($c['birthdays'] as $birthday) {
					if (isset($birthday['date'], $birthday['date']['year'], $birthday['date']['month'], $birthday['date']['day'])) {
						$date = new DateTime($birthday['date']['year'] . '-' . $birthday['date']['month'] . '-' . $birthday['date']['day']);
						$strDate = $date->format('Ymd');

						$type = ['VALUE' => 'DATE'];
						$prop = $vCard->createProperty('BDAY', $strDate, $type);
						$vCard->add($prop);
					} elseif (isset($birthday['date'], $birthday['date']['month'], $birthday['date']['day'])) {
						$type = ['VALUE' => 'DATE'];
						$month = $birthday['date']['month'];
						$month = strlen($month) === 2 ? $month : '0' . $month;
						$day = $birthday['date']['day'];
						$day = strlen($day) === 2 ? $day : '0' . $day;
						if (strlen($month) === 2 && strlen($day) === 2) {
							$prop = $vCard->createProperty('BDAY', '--' . $month . $day, $type);
							$vCard->add($prop);
						}
					} elseif (isset($birthday['text']) && is_string($birthday['text'])) {
						$type = ['VALUE' => 'text'];
						$prop = $vCard->createProperty('BDAY', $birthday['text'], $type);
						$vCard->add($prop);
					}
				}
			}

			if (isset($c['nicknames']) && is_array($c['nicknames'])) {
				foreach ($c['nicknames'] as $nick) {
					if (isset($nick['value'])) {
						$prop = $vCard->createProperty('NICKNAME', $nick['value']);
						$vCard->add($prop);
					}
				}
			}

			if (isset($c['emailAddresses']) && is_array($c['emailAddresses'])) {
				/** @var array{value?: string, type?: string} $email */
				foreach ($c['emailAddresses'] as $email) {
					if (isset($email['value'])) {
						$addrType = $email['type'] ?? '';
						$type = $addrType ? ['TYPE' => strtoupper($addrType)] : null;
						$prop = $vCard->createProperty('EMAIL', $email['value'], $type);
						$vCard->add($prop);
					}
				}
			}

			if (isset($c['phoneNumbers']) && is_array($c['phoneNumbers'])) {
				foreach ($c['phoneNumbers'] as $ph) {
					if (isset($ph['value'])) {
						$numberType = str_replace('mobile', 'cell', $ph['type'] ?? '');
						$numberType = str_replace('main', '', $numberType);
						$numberType = $numberType ?: 'home';
						$type = ['TYPE' => strtoupper($numberType)];
						$prop = $vCard->createProperty('TEL', $ph['value'], $type);
						$vCard->add($prop);
					}
				}
			}

			// we just take first org
			if (isset($c['organizations']) && is_array($c['organizations'])) {
				/** @var array{title?: string, name?: string} $org */
				foreach ($c['organizations'] as $org) {
					$name = $org['name'] ?? '';
					if ($name) {
						$prop = $vCard->createProperty('ORG', $name);
						$vCard->add($prop);
					}

					$title = $org['title'] ?? '';
					if ($title) {
						$prop = $vCard->createProperty('TITLE', $title);
						$vCard->add($prop);
					}
					break;
				}
			}

			if ($existingContact === null || $existingContact === false) {
				try {
					$this->cdBackend->createCard($key, $objectUri, $vCard->serialize());
					$nbAdded++;
				} catch (Throwable|Exception $e) {
					$this->logger->warning('Error when creating contact', ['exception' => $e, 'contact' => $c, 'app' => Application::APP_ID]);
				}
			} else {
				try {
					$this->cdBackend->updateCard($key, $existingContact['uri'] ?? $objectUri, $vCard->serialize());
					$nbUpdated++;
				} catch (Throwable|Exception $e) {
					$this->logger->warning('Error when updating contact', ['exception' => $e, 'contact' => $c, 'app' => Application::APP_ID]);
				}
			}
		}

		// Check for error after exhausting the generator but before deleting unseen items.
		$contactGeneratorReturn = $contacts->getReturn();
		if (isset($contactGeneratorReturn['error'])) {
			$this->logger->error('Google Contacts API error: ' . $contactGeneratorReturn['error'], ['app' => Application::APP_ID]);
			return [ 'error' => $contactGeneratorReturn['error'] ];
		}

		// Anything still unseen was deleted in Google Contacts
		// Reflect that here, but only for cards we created (namespaced URIs)
		foreach ($unseenURIs as $uri) {
			try {
				$this->cdBackend->deleteCard($key, $uri);
				$nbDeleted++;
			} catch (Throwable|Exception $e) {
				$this->logger->warning('Error when deleting contact', ['exception' => $e, 'app' => Application::APP_ID]);
			}
		}

		$this->logger->debug($totalContactNumber . ' contacts seen', ['app' => Application::APP_ID]);
		$this->logger->debug($nbAdded . ' contacts imported', ['app' => Application::APP_ID]);

		return [
			'nbSeen' => $totalContactNumber,
			'nbAdded' => $nbAdded,
			'nbUpdated' => $nbUpdated,
			'nbDeleted' => $nbDeleted,
		];
	}

	/**
	 * Import contacts with a lock to prevent concurrent runs, and set the user
	 * scope since this can be called from a background job.
	 *
	 * @param string $userId
	 * @param ?string $uri
	 * @param int $key
	 * @param ?string $newAddrBookName
	 * @return array{error: string}|array{nbSeen: int, nbAdded: int, nbUpdated: int, nbDeleted: int}
	 */
	public function safeImportContacts(string $userId, ?string $uri, int $key, ?string $newAddrBookName): array {
		$startTime = microtime(true);
		$this->logger->debug("Starting contacts import in address book $key", ['app' => $this->appName]);

		$lockFile = sys_get_temp_dir()
			. "/nextcloud_google_synchronization_contacts_import_$key.lock";

		if (file_exists($lockFile)) {
			throw new Exception('Could not acquire lock');
		}

		touch($lockFile);

		try {
			// Background jobs don't run in a user session, set the scope so
			// address book operations resolve to the right user
			$this->userScopeService->setUserScope($userId);
			$this->userScopeService->setFilesystemScope($userId);
			$result = $this->importContacts($userId, $uri, $key, $newAddrBookName, true);
			if (isset($result['error']) && $result['error'] === 'no such address book') {
				// the synced address book was deleted, drop the job
				$this->unregisterSyncContacts($userId, $key);
			}
			return $result;
		} finally {
			$this->logger->debug('Elapsed time is: ' . (string)(microtime(true) - $startTime) . ' seconds', ['app' => $this->appName]);
			try {
				unlink($lockFile);
			} catch (Exception) {
			}
		}
	}

	/**
	 * Delete all the registered contacts sync jobs from the database.
	 */
	public function deleteBackgroundJobs(): void {
		$this->jobList->remove(ImportContactsJob::class);
	}

	/**
	 * Check if a background job is registered.
	 *
	 * @param string $userId The user id of the job.
	 * @param int $key The address book key of the job.
	 * @return bool Whether the job with the given parameters is registered.
	 */
	public function isJobRegisteredForAddressBook(string $userId, int $key): bool {
		foreach ($this->jobList->getJobsIterator(ImportContactsJob::class, null, 0) as $job) {
			$args = $job->getArgument();

			if ($args['user_id'] == $userId && $args['address_book_key'] == $key) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Register an address book to periodically be synced and kept up to date in
	 * the background.
	 *
	 * @param string $userId
	 * @param ?string $uri
	 * @param int $key
	 * @param ?string $newAddrBookName
	 * @return array{error: string, key?: int, uri?: string, name?: string, exists?: bool}|null
	 */
	public function registerSyncContacts(string $userId, ?string $uri, int $key, ?string $newAddrBookName): ?array {
		$addressBook = $this->getOrCreateAddressBook($userId, $uri, $key, $newAddrBookName);
		if (isset($addressBook['error'])) {
			return $addressBook;
		}

		$argument = [
			'user_id' => $userId,
			'address_book_key' => $addressBook['key'],
			'address_book_uri' => $addressBook['uri'],
			'address_book_name' => $addressBook['name'],
		];

		foreach ($this->jobList->getJobsIterator(ImportContactsJob::class, null, 0) as $job) {
			$args = $job->getArgument();

			if ($args['user_id'] == $argument['user_id'] && $args['address_book_key'] == $argument['address_book_key']) {
				$job->setArgument($argument);
				return null;
			}
		}

		$this->jobList->add(ImportContactsJob::class, $argument);
		return null;
	}

	/**
	 * Unregister an address book to periodically be synced and kept up to date
	 * in the background.
	 *
	 * @param string $userId
	 * @param int $key
	 * @return void
	 */
	public function unregisterSyncContacts(string $userId, int $key): void {
		foreach ($this->jobList->getJobsIterator(ImportContactsJob::class, null, 0) as $job) {
			/** @var array{user_id: string, address_book_key: int} $args */
			$args = $job->getArgument();

			if ($args['user_id'] == $userId && $args['address_book_key'] == $key) {
				$this->jobList->remove($job, $args);
				return;
			}
		}
	}
}
