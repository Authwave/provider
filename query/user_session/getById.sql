select
	id,
	userId,
	createdAt,
	expiresAt,
	endedAt,
	lastActivityAt,
	idleTimeoutMinutes,
	managed,
	clientEnforced

from
	UserSession

where
	id = ?
