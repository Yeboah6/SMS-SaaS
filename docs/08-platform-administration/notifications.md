# Notification centre

Uses Laravel's database notifications (`notifications` table, one row per recipient) so read state is per administrator. `PlatformNotifier` sends `PlatformAlert` to every active user who holds `platform.notifications.view`; school users and platform users without that permission receive nothing.

Sources that exist now: new school registration, school suspension/reactivation, new support ticket, and a generic `system` category. Subscription and payment categories exist in the filter list but nothing produces them yet.

Platform settings can switch the registration, school-status and support notifications off. The header bell shows the unread count and the latest eight alerts; `/platform/notifications` lists all with category and read/unread filters, mark as read and mark all as read. Every read action goes through the signed-in user's own notifications, so another administrator's notification is a 404.
