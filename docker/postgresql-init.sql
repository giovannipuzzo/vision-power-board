\getenv forum_user FORUM_DB_USER
\getenv forum_password FORUM_DB_PASSWORD
\getenv forum_database POSTGRES_DB
CREATE ROLE :"forum_user" LOGIN PASSWORD :'forum_password';
ALTER DATABASE :"forum_database" OWNER TO :"forum_user";
