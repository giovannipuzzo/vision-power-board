<?php
declare(strict_types=1);

// Chaque fonction choisit l’implémentation du dépôt selon la connexion ouverte par connection().
// PDO couvre MySQL, MariaDB et PostgreSQL ; MongoAdapter couvre MongoDB.

function accountRepository(PDO|MongoAdapter $db): AccountRepository {
    return $db instanceof MongoAdapter ? new MongoAccountRepository($db) : new PdoAccountRepository($db);
}
function metadataRepository(PDO|MongoAdapter $db): MetadataRepository {
    return $db instanceof MongoAdapter ? new MongoMetadataRepository($db) : new PdoMetadataRepository($db);
}
function presenceRepository(PDO|MongoAdapter $db): PresenceRepository {
    return $db instanceof MongoAdapter ? new MongoPresenceRepository($db) : new PdoPresenceRepository($db);
}
function boardIndexRepository(PDO|MongoAdapter $db): BoardIndexRepository {
    return $db instanceof MongoAdapter ? new MongoBoardIndexRepository($db) : new PdoBoardIndexRepository($db);
}
function boardHomeRepository(PDO|MongoAdapter $db): BoardHomeRepository {
    return $db instanceof MongoAdapter ? new MongoBoardHomeRepository($db) : new PdoBoardHomeRepository($db);
}
function forumCatalogRepository(PDO|MongoAdapter $db): ForumCatalogRepository {
    return $db instanceof MongoAdapter ? new MongoForumCatalogRepository($db) : new PdoForumCatalogRepository($db);
}
function publicationRepository(PDO|MongoAdapter $db): PublicationRepository {
    return $db instanceof MongoAdapter ? new MongoPublicationRepository($db) : new PdoPublicationRepository($db);
}
function communityRepository(PDO|MongoAdapter $db): CommunityRepository {
    return $db instanceof MongoAdapter ? new MongoCommunityRepository($db) : new PdoCommunityRepository($db);
}
function memberServicesRepository(PDO|MongoAdapter $db): MemberServicesRepository {
    return $db instanceof MongoAdapter ? new MongoMemberServicesRepository($db) : new PdoMemberServicesRepository($db);
}
function administrationRepository(PDO|MongoAdapter $db): AdministrationRepository {
    return $db instanceof MongoAdapter ? new MongoAdministrationRepository($db) : new PdoAdministrationRepository($db);
}
function attachmentRepository(PDO|MongoAdapter $db): AttachmentRepository {
    return $db instanceof MongoAdapter ? new MongoAttachmentRepository($db) : new PdoAttachmentRepository($db);
}
function topicListRepository(PDO|MongoAdapter $db): TopicListRepository {
    return $db instanceof MongoAdapter ? new MongoTopicListRepository($db) : new PdoTopicListRepository($db);
}
function topicPageRepository(PDO|MongoAdapter $db): TopicPageRepository {
    return $db instanceof MongoAdapter ? new MongoTopicPageRepository($db) : new PdoTopicPageRepository($db);
}
function moderationRepository(PDO|MongoAdapter $db): ModerationRepository {
    return $db instanceof MongoAdapter ? new MongoModerationRepository($db) : new PdoModerationRepository($db);
}
function feedRepository(PDO|MongoAdapter $db): FeedRepository {
    return $db instanceof MongoAdapter ? new MongoFeedRepository($db) : new PdoFeedRepository($db);
}
function settingsRepository(PDO|MongoAdapter $db): SettingsRepository {
    return $db instanceof MongoAdapter ? new MongoSettingsRepository($db) : new PdoSettingsRepository($db);
}
function rateLimitRepository(PDO|MongoAdapter $db): RateLimitRepository {
    return $db instanceof MongoAdapter ? new MongoRateLimitRepository($db) : new PdoRateLimitRepository($db);
}
function mailQueueRepository(PDO|MongoAdapter $db): MailQueueRepository {
    return $db instanceof MongoAdapter ? new MongoMailQueueRepository($db) : new PdoMailQueueRepository($db);
}
