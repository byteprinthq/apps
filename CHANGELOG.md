# Changelog

## 1.0.3

- Nothing from a repository goes into the folder .factorio of the extension Factorio
- Nor into the folder .files-uploads, where Files keeps uploads that are not finished; it stays out of packages too
- The words of its pages come with them instead of from the panel, so a page no longer waits for the panel a second time
- With no app set up, Apps no longer does anything in the background at night
- The look after the apps happens in the queue: a node or a repository that does not answer no longer holds up the schedules of the panel
- The dialogs no longer make the whole panel slow to update

## 1.0.2

- The folders of Terraria, Palworld and Templates never go into a package
- Every page of the panel starts faster: the addresses of Apps are only read when somebody asks for them
- The README says which tables stay when it is removed, and how to delete them

## 1.0.1

- Asking for the webhook while automatic updates are off says to turn on updates by webhook, not to connect a repository

## 1.0.0

First version.

- Work in the background no longer lets the memory of the panel's queue grow from hour to hour.
- What was done on a deleted server goes with it, also when no other server has code from Git
