update ApplicationDeployment set providerHost = :host, clientHost = :origin
where id = :id and applicationId = :applicationId
