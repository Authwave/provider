<?php
namespace Authwave\Dns;

use Authwave\Model\ApplicationDeployment;
use RuntimeException;

/** The deployment is committed; only the subsequent DNS operation failed. */
class DeploymentProvisioningFailed extends RuntimeException {
	public function __construct(public readonly ApplicationDeployment $deployment,
		RuntimeException $previous) {
		parent::__construct("Deployment saved, but DNS provisioning failed: " . $previous->getMessage(),
			previous: $previous);
	}
}
