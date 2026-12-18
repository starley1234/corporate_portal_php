"""Small, standalone IMAP reader: read mail, normalize it, and hand it off."""

from .reader import Attachment, EmailMessage, ImapConfig, ImapReader, parse_email

__all__ = ["Attachment", "EmailMessage", "ImapConfig", "ImapReader", "parse_email"]
