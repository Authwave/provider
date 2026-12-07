select count(*)
from Application
inner join UserAdmin on UserAdmin.applicationId = Application.id
inner join ApplicationDeployment on ApplicationDeployment.id = Application.productionApplicationDeploymentId
and ApplicationDeployment.applicationId = Application.id
where UserAdmin.userId = ?
