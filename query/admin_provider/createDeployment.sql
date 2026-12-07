insert into ApplicationDeployment (id, applicationId, title, secret, providerHost, clientHost, clientLoginPath)
values (:id, :applicationId, 'Administration', :secret, :host, :origin, '/admin/')
