select
	code

from
	UserAuthCode

where
	userId = ?
and
	createdAt > ?

order by
	createdAt desc

limit
	1
