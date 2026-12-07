<?php
namespace Authwave\Admin\Onboarding;

use Authwave\Model\{ApplicationDeployment, ApplicationRepository};
use GT\Database\Database;
use GT\Http\Uri;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/** The provider's own login identity, separate from customer applications. */
readonly class AdminProvider {
	public const APPLICATION_ID = "AUTHWAVE_ADMIN";
	public const DEPLOYMENT_ID = "AUTHWAVE_ADMIN_LOGIN";
	private string $host;

	public function __construct(private Database $database,
		private ApplicationRepository $applications, ?string $host = null) {
		$host = strtolower(trim($host ?? ""));
		if($host !== "" && (!preg_match('/^[a-z0-9]+(?:[.\-][a-z0-9]+)*(?::[0-9]{1,5})?$/D', $host)
		|| (($port = (new Uri("https://$host"))->getPort()) !== null && ($port < 1 || $port > 65535)))) {
			throw new InvalidArgumentException("Configure admin_host as a hostname with an optional port.");
		}
		$this->host = preg_replace('/:443$/', '', $host);
	}

	public function matches(Uri $uri):bool {
		$port = $uri->getPort();
		$host = strtolower($uri->getHost()) . ($port && $port !== 443 ? ":$port" : "");
		return $this->host !== "" && $host === $this->host;
	}

	public function deployment(Uri $uri):ApplicationDeployment {
		if(!$this->matches($uri)) {
			throw new InvalidArgumentException("This request is not on the configured admin host.");
		}
		if($deployment = $this->applications->getDeploymentById(self::DEPLOYMENT_ID)) {
			if($deployment->applicationId !== self::APPLICATION_ID) {
				throw new UnexpectedValueException(
					"The reserved admin deployment belongs to another application.");
			}
			$origin = $uri->getScheme() . "://" . $this->host;
			if($deployment->providerHost !== $this->host || $deployment->clientHost !== $origin) {
				$this->database->queryCollection("admin_provider")->update("updateDeployment", [
					"id" => self::DEPLOYMENT_ID, "applicationId" => self::APPLICATION_ID,
					"host" => $this->host, "origin" => $origin,
				]);
				return $this->applications->getDeploymentById(self::DEPLOYMENT_ID)
					?? throw new UnexpectedValueException("The admin deployment could not be loaded.");
			}
			return $deployment;
		}
		$connection = $this->database->getDriver()->getConnection();
		$connection->beginTransaction();
		try {
			$queries = $this->database->queryCollection("admin_provider");
			if(!$this->applications->getById(self::APPLICATION_ID)) {
				$queries->insert("createApplication", ["id" => self::APPLICATION_ID]);
			}
			$queries->insert("createDeployment", ["id" => self::DEPLOYMENT_ID,
				"applicationId" => self::APPLICATION_ID, "secret" => bin2hex(random_bytes(16)),
				"host" => $this->host, "origin" => $uri->getScheme() . "://" . $this->host]);
			$connection->commit();
		}
		catch(Throwable $error) {
			if($connection->inTransaction()) {
				$connection->rollBack();
			}
			// Another first request may have provisioned the identity concurrently.
			if(!$this->applications->getDeploymentById(self::DEPLOYMENT_ID)) {
				throw $error;
			}
		}
		return $this->applications->getDeploymentById(self::DEPLOYMENT_ID)
			?? throw new UnexpectedValueException("The admin deployment could not be loaded.");
	}
}
