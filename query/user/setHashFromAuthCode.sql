update User
set hash = coalesce((
	select UserAuthCode.hash from UserAuthCode
	where UserAuthCode.userId = ? and UserAuthCode.code = ? and UserAuthCode.hash is not null
	order by UserAuthCode.createdAt desc
	limit 1
), hash)
where id = ?
