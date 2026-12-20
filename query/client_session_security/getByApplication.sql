select deployment.id, deployment.title, coalesce(security.regeneration, 'unknown') as regeneration
from ApplicationDeployment as deployment
left join ClientSessionSecurity as security on security.deploymentId = deployment.id
where deployment.applicationId = ?
order by deployment.title, deployment.id
