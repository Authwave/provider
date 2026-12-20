<?php
namespace Authwave\Security;

use GT\Http\ResponseStatusException\ResponseStatusException;

class UnsupportedSessionManagement extends ResponseStatusException {
	public function getHttpCode():int {
		return 400;
	}
}
