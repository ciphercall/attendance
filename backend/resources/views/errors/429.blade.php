@extends('errors.minimal')

@section('code', '429')
@section('title', 'Too many requests')
@section('heading', 'Slow down for a moment')
@section('message', 'Too many requests reached the server in a short time. Wait a few seconds and try again.')
