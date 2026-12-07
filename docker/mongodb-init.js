// Exécuté une seule fois, à la création du volume : compte du forum limité à sa propre base.
const name = process.env.MONGO_INITDB_DATABASE;
db.getSiblingDB(name).createUser({
  user: process.env.FORUM_DB_USER,
  pwd: process.env.FORUM_DB_PASSWORD,
  roles: [{role: 'readWrite', db: name}],
});
