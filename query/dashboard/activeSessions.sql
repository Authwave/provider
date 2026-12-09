select s.userId, s.createdAt, s.expiresAt, s.endedAt,
 s.lastActivityAt, s.idleTimeoutMinutes, s.managed, s.clientEnforced
from UserSession s
inner join User u on u.id = s.userId
inner join ApplicationDeployment d on d.id = u.applicationDeploymentId
where d.applicationId = :applicationId
and s.createdAt <= :now
and exists (select 1 from UserAdmin administrator
 where administrator.userId = :actorId and administrator.applicationId = d.applicationId)
order by s.userId, s.createdAt, s.id
