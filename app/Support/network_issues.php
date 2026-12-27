<?php
declare(strict_types=1);

function hudson_network_issues_active(): array
{
    return hudson_database()->query('SELECT n.*,u.first_name,u.last_name FROM network_issues n LEFT JOIN users u ON u.id=n.created_by_admin_id WHERE n.closed_at IS NULL ORDER BY n.created_at DESC,n.id DESC')->fetchAll();
}

function hudson_network_issues_closed(): array
{
    return hudson_database()->query('SELECT n.*,u.first_name,u.last_name,c.first_name AS closed_first_name,c.last_name AS closed_last_name FROM network_issues n LEFT JOIN users u ON u.id=n.created_by_admin_id LEFT JOIN users c ON c.id=n.closed_by_admin_id WHERE n.closed_at IS NOT NULL ORDER BY n.closed_at DESC,n.id DESC')->fetchAll();
}

function hudson_network_issue_create(array$input,int$adminId): int
{
    $message=trim((string)($input['issue_text']??''));$estimate=trim((string)($input['estimated_time']??''));
    if($message===''||hudson_text_length($message)>2000)throw new InvalidArgumentException('Enter a network issue message of 2,000 characters or fewer.');
    if($estimate===''||hudson_text_length($estimate)>160)throw new InvalidArgumentException('Enter an estimated recovery time of 160 characters or fewer.');
    $q=hudson_database()->prepare('INSERT INTO network_issues(issue_text,estimated_time,created_by_admin_id)VALUES(?,?,?)');$q->execute([$message,$estimate,$adminId]);return(int)hudson_database()->lastInsertId();
}

function hudson_network_issue_close(int$id,int$adminId): void
{
    $q=hudson_database()->prepare('UPDATE network_issues SET closed_at=NOW(),closed_by_admin_id=? WHERE id=? AND closed_at IS NULL');$q->execute([$adminId,$id]);if(!$q->rowCount())throw new RuntimeException('That active network issue was not found.');
}
