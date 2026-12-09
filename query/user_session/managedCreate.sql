insert into UserSession (id, userId, createdAt, expiresAt, lastActivityAt, idleTimeoutMinutes, managed, clientEnforced)
values (:id, :userId, :createdAt, :expiresAt, :lastActivityAt, :idleTimeoutMinutes, 1, :clientEnforced)
