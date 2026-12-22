<?php

namespace App\Enums;

/** What became of one text handed to Twilio. */
enum TextOutcome
{
    case Sent;

    /** They answered STOP; Twilio sends them nothing until they text START. */
    case Stopped;

    /** Twilio said no: trying again gives the same answer. */
    case Refused;

    /** It certainly did not leave: no connection, or Twilio was too busy. */
    case NotSent;

    /** A timeout or an error after it was handed over: it may have gone out. */
    case Unknown;
}
